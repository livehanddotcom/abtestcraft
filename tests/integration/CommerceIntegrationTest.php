<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\events\OrderStatusEvent;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\OrderHistory;
use craft\commerce\models\OrderStatus;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\OrderHistories;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use yii\base\Event;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\jobs\RecheckExcludedStatusesJob;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\CommerceService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\tests\Support\Statements;

/**
 * Commerce goals: linking carts and orders to test visitors, order values,
 * refunds, excluded statuses, Added to cart, and what's forgotten when.
 *
 * Needs Craft Commerce installed on the test site; the Commerce CI job runs
 * these, and the other jobs leave the group out.
 *
 * @group commerce
 */
class CommerceIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    /** @var Order[] */
    private array $orders = [];

    /** @var int[] */
    private array $statusIds = [];

    private string $visitorId;

    private CommerceService $commerce;

    private string $originalRevenue;

    private array $originalExcluded;

    private bool $originalConsent;

    private string $originalMode;

    private int $startedAt;

    /** @var array<string, ?string> The recheck's state before the test */
    private array $originalState = [];

    private const RECHECK_JOB = 'Rechecking A/B test orders after the excluded order statuses changed';

    private const RECHECK_STATE = ['excludedStatusesChecked', 'excludedStatusesRecheckQueued'];

    protected function _before(): void
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            $this->fail('Craft Commerce must be installed for the commerce group');
        }
        $this->commerce = ABTestCraft::getInstance()->commerce;
        $this->startedAt = time();
        foreach (self::RECHECK_STATE as $key) {
            $this->originalState[$key] = ABTestCraft::getInstance()->state->get($key);
        }
        $this->visitorId = StringHelper::UUID();
        $settings = ABTestCraft::getInstance()->getSettings();
        $this->originalRevenue = $settings->revenueCounts;
        $this->originalExcluded = $settings->excludedOrderStatuses;
        $this->originalConsent = $settings->requireConsent;
        $this->originalMode = $settings->conversionCountingMode;
        $settings->conversionCountingMode = Settings::COUNTING_PER_GOAL_TYPE;
        // Whatever the site's settings: the tests that need consent turn it on
        $settings->requireConsent = false;
        unset($_COOKIE['_abtestcraft_vid']);

        // A visitor's browser
        Craft::$app->getRequest()->getHeaders()->set(
            'User-Agent',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_1) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Safari/605.1.15'
        );
        $this->resetVisitorFilter();
    }

    /**
     * The visitor filter decides once per request; these tests change consent mid-way
     */
    private function resetVisitorFilter(): void
    {
        $property = new \ReflectionProperty(\livehand\abtestcraft\services\VisitorFilterService::class, 'excluded');
        $property->setValue(ABTestCraft::getInstance()->visitorFilter, null);
    }

    protected function _after(): void
    {
        foreach ($this->orders as $order) {
            if ($order->id) {
                Craft::$app->getElements()->deleteElementById($order->id, Order::class, null, true);
            }
        }
        foreach ($this->testIds as $id) {
            foreach (['daily_stats', 'segment_stats', 'visitor_goals', 'orders', 'visitors', 'goals', 'variants'] as $table) {
                Db::delete("{{%abtestcraft_{$table}}}", ['testId' => $id]);
            }
            TestRecord::deleteAll(['id' => $id]);
        }
        Db::delete(CommerceService::CARTS_TABLE, ['visitorId' => $this->visitorId]);
        foreach ($this->statusIds as $id) {
            Db::delete('{{%commerce_orderstatuses}}', ['id' => $id]);
        }
        // Rules checks these tests queued (the test site's queue is shared)
        foreach ($this->testIds as $id) {
            Craft::$app->getCache()->delete(\livehand\abtestcraft\jobs\CheckTestRulesJob::cacheKey($id));
        }
        Db::delete('{{%queue}}', [
            'and',
            ['description' => 'Checking an A/B test after new orders'],
            ['>=', 'timePushed', $this->startedAt],
        ]);
        Db::delete('{{%queue}}', ['and', ['description' => self::RECHECK_JOB], ['>=', 'timePushed', $this->startedAt]]);
        foreach ($this->originalState as $key => $value) {
            if ($value === null) {
                Db::delete('{{%abtestcraft_state}}', ['key' => $key]);
            } else {
                ABTestCraft::getInstance()->state->set($key, $value);
            }
        }
        $settings = ABTestCraft::getInstance()->getSettings();
        $settings->revenueCounts = $this->originalRevenue;
        $settings->excludedOrderStatuses = $this->originalExcluded;
        $settings->requireConsent = $this->originalConsent;
        $settings->conversionCountingMode = $this->originalMode;
        unset($_COOKIE['_abtestcraft_vid'], $_COOKIE['_abtestcraft_consent']);
        Craft::$app->getRequest()->getHeaders()->remove('User-Agent');
        $this->resetVisitorFilter();
    }

    // ========================================
    // Linking orders to visitors
    // ========================================

    public function testOrderCompletedInTheVisitorsOwnRequestCounts(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        $this->complete($order);

        $row = $this->orderRow($test, $order);
        $this->assertNotNull($row);
        $this->assertSame('variant', $row['variant']);
        $this->assertEquals(30, (float) $row['amountNet']);
        $this->assertEquals(30, (float) $row['amountTotal']);
        $this->assertTrue((bool) $row['countsAsPurchase']);
        $this->assertSame(1, $this->buyers($test));
        $this->assertSame(1, $this->buyers($test, TrackingService::ANY_GOAL));
        $this->assertFalse($this->cartLinked($order), 'The cart link goes when the order completes');
    }

    public function testOrderCompletedWithoutTheVisitorsCookiesUsesTheCartLink(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->assertTrue($this->cartLinked($order), 'Linked while shopping');

        // A payment provider's webhook: no visitor cookie
        unset($_COOKIE['_abtestcraft_vid']);
        $this->complete($order);

        $this->assertNotNull($this->orderRow($test, $order));
        $this->assertSame(1, $this->buyers($test));
    }

    public function testAnOrderCompletedTwiceCountsOnce(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        // The completion event again (Commerce fires it from several places)
        $this->assertSame(0, $this->commerce->recordOrder($order));
        $this->assertSame(1, (int) (new Query())->from(CommerceService::ORDERS_TABLE)->where(['testId' => $test->id])->count());
        $this->assertSame(1, $this->buyers($test));
    }

    public function testARepeatedCompletionInsideATransactionLeavesItUsable(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        // A gateway's webhook handler, say, that completes orders inside its own transaction: on Postgres a
        // failed insert there would abort the whole transaction, and the site's next query would fail
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $this->assertSame(0, $this->commerce->recordOrder($order));
            $this->assertSame(1, (int) (new Query())->from(CommerceService::ORDERS_TABLE)->where(['testId' => $test->id])->count());
        } finally {
            $transaction->rollBack();
        }
    }

    public function testVisitorAssignedAfterTheCartWasCreatedStillCounts(): void
    {
        $test = $this->createTest();
        $_COOKIE['_abtestcraft_vid'] = $this->visitorId;
        $order = $this->createCart(30.0);
        $this->assign($test);

        $this->complete($order);

        $this->assertNotNull($this->orderRow($test, $order));
    }

    /**
     * Their browser put them in the test, on a copy of the page from Cloudflare. Its report of that can be lost, or
     * still be on its way when they buy.
     */
    public function testSomeoneTheServerHasntHeardOfYetIsCountedByTheirCookies(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_PURCHASE, Goal::TYPE_ADD_TO_CART]]);
        [$cookie, $value] = ABTestCraft::getInstance()->assignment->cookieOf($test, 'variant');
        $_COOKIE = ['_abtestcraft_vid' => $this->visitorId, $cookie => $value] + $_COOKIE;
        try {
            $order = $this->createCart(30.0);
            $this->assertSame(1, $this->buyers($test, Goal::TYPE_ADD_TO_CART));
            $this->assertTrue($this->cartLinked($order));
            $this->complete($order);

            $this->assertSame('variant', $this->orderRow($test, $order)['variant'] ?? null);
            $this->assertSame(1, $this->buyers($test));
            $this->assertCount(1, VisitorRecord::findAll(['testId' => $test->id]));

            // Somebody else's cart, completed in their request, puts neither of them in a test
            $other = $this->createTest();
            [$others, $value] = ABTestCraft::getInstance()->assignment->cookieOf($other, 'variant');
            $theirs = $this->createCart(30.0);
            unset($_COOKIE[$cookie]);
            $_COOKIE = ['_abtestcraft_vid' => StringHelper::UUID(), $others => $value] + $_COOKIE;
            $this->complete($theirs);
            $this->assertNull($this->orderRow($other, $theirs));
            $this->assertCount(0, VisitorRecord::findAll(['testId' => $other->id]));
        } finally {
            unset($_COOKIE[$cookie], $_COOKIE[$others ?? '']);
        }
    }

    /** ... also if this server put them in another test meanwhile */
    public function testSomeoneItKnowsFromAnotherTestIsCountedByTheirCookiesToo(): void
    {
        $known = $this->createTest();
        $this->assign($known);
        $test = $this->createTest();
        [$cookie, $value] = ABTestCraft::getInstance()->assignment->cookieOf($test, 'variant');
        $_COOKIE[$cookie] = $value;
        try {
            $this->complete($this->createCart(30.0));
        } finally {
            unset($_COOKIE[$cookie]);
        }
        $this->assertSame([1, 1], [$this->buyers($known), $this->buyers($test)]);
    }

    public function testVisitorsWithoutACookieOrALinkAreIgnored(): void
    {
        $test = $this->createTest();
        $order = $this->createCart(30.0);

        $this->complete($order);

        $this->assertNull($this->orderRow($test, $order));
        $this->assertFalse($this->cartLinked($order));
    }

    public function testPausedAndEndedTestsDontCount(): void
    {
        $paused = $this->createTest(['status' => Test::STATUS_PAUSED]);
        $ended = $this->createTest(['status' => Test::STATUS_COMPLETED]);
        $this->assign($paused);
        $this->assign($ended);
        $order = $this->createCart(30.0);

        $this->complete($order);

        $this->assertNull($this->orderRow($paused, $order));
        $this->assertNull($this->orderRow($ended, $order));
    }

    public function testTestsWithoutAPurchasesGoalDontCount(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_PHONE]]);
        $this->assign($test);
        $order = $this->createCart(30.0);

        $this->complete($order);

        $this->assertNull($this->orderRow($test, $order));
    }

    public function testAnOrderCountsInEveryRunningTestTheVisitorIsIn(): void
    {
        $first = $this->createTest();
        $second = $this->createTest();
        $this->assign($first, 'control');
        $this->assign($second, 'variant');
        $order = $this->createCart(30.0);

        $this->complete($order);

        $this->assertSame('control', $this->orderRow($first, $order)['variant']);
        $this->assertSame('variant', $this->orderRow($second, $order)['variant']);
    }

    /**
     * A site has one store and a store can serve several sites. An order
     * counts only in tests on its store's sites. Needs a second store serving
     * a site of its own (the Commerce CI job creates one).
     */
    public function testAnOrderFromAnotherStoreDoesntCount(): void
    {
        [$otherStoreId, $otherSiteId] = $this->secondStore();

        // A test on the second store's site; the order is from the primary store
        $test = $this->createTest(['siteId' => $otherSiteId]);
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $this->assertNull($this->orderRow($test, $order));

        // The same test counts an order from its own store
        $own = $this->createCart(27.0, $otherStoreId);
        $this->complete($own);
        $this->assertNotNull($this->orderRow($test, $own));
    }

    public function testOrdersAreRecordedInTheirStoresCurrency(): void
    {
        [$otherStoreId, $otherSiteId] = $this->secondStore();
        $primary = Commerce::getInstance()->getStores()->getPrimaryStore();
        $other = Commerce::getInstance()->getStores()->getStoreById($otherStoreId);
        if ((string) $other->getCurrency() === (string) $primary->getCurrency()) {
            $this->fail('The second store needs a currency of its own');
        }

        $english = $this->createTest();
        $french = $this->createTest(['siteId' => $otherSiteId]);
        $this->assign($english);
        $this->assign($french);
        $usd = $this->createCart(30.0);
        $this->complete($usd);
        $eur = $this->createCart(27.0, $otherStoreId);
        $this->complete($eur);

        $this->assertSame((string) $primary->getCurrency(), $this->orderRow($english, $usd)['currency']);
        $this->assertSame((string) $other->getCurrency(), $this->orderRow($french, $eur)['currency']);
        $this->assertEquals(27, (float) $this->orderRow($french, $eur)['amountNet']);
        $this->assertNull($this->orderRow($english, $eur));
        $this->assertNull($this->orderRow($french, $usd));
    }

    public function testAVariantSwitchedOffBeforeTheOrderDoesntCount(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        Db::update('{{%abtestcraft_variants}}', ['disabledAt' => Db::prepareDateForDb(new DateTime())], ['testId' => $test->id]);
        $order = $this->createCart(30.0);

        $this->complete($order);

        $this->assertNull($this->orderRow($test, $order));
        $this->assertSame(0, $this->buyers($test));
    }

    public function testDummyGatewayOrdersAreNeverCounted(): void
    {
        $dummy = null;
        foreach (Commerce::getInstance()->getGateways()->getAllGateways() as $gateway) {
            if ($gateway instanceof \craft\commerce\gateways\Dummy) {
                $dummy = $gateway;
            }
        }
        if ($dummy === null) {
            $this->markTestIncomplete('No Dummy gateway on this site');
        }

        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $order->gatewayId = $dummy->id;

        $this->complete($order);

        $this->assertNull($this->orderRow($test, $order));
        $this->assertFalse($this->cartLinked($order));
    }

    public function testConsentWithdrawnBeforeTheOrderForgetsTheCart(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->assertTrue($this->cartLinked($order));

        ABTestCraft::getInstance()->getSettings()->requireConsent = true;
        $_COOKIE['_abtestcraft_consent'] = '0';
        $this->resetVisitorFilter();
        ABTestCraft::getInstance()->consent->removeCookiesWithoutConsent();
        $this->assertFalse($this->cartLinked($order));

        // Completed later in a webhook: nobody to credit
        $this->complete($order);
        $this->assertNull($this->orderRow($test, $order));
    }

    public function testWithoutConsentTheCartIsntLinked(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        ABTestCraft::getInstance()->getSettings()->requireConsent = true;
        $_COOKIE['_abtestcraft_consent'] = '0';
        $this->resetVisitorFilter();

        $order = $this->createCart(30.0);

        $this->assertFalse($this->cartLinked($order));
    }

    public function testConsentWithdrawnAtCheckoutDoesntCount(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->assertTrue($this->cartLinked($order));

        // Withdrawn on the checkout page: not a test's page, so the cookies and the link are still there
        ABTestCraft::getInstance()->getSettings()->requireConsent = true;
        $_COOKIE['_abtestcraft_consent'] = '0';
        $this->resetVisitorFilter();
        $this->complete($order);

        $this->assertNull($this->orderRow($test, $order));
        $this->assertSame(0, $this->buyers($test));
        $this->assertFalse($this->cartLinked($order));
    }

    /**
     * "Exclude control panel users": an editor who logs in after their cart was linked (testing checkout on
     * the live site) and completes the order isn't counted
     */
    public function testAControlPanelUserWhoLoggedInAfterTheCartWasLinkedIsntCounted(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->assertTrue($this->cartLinked($order));

        $admin = \craft\elements\User::find()->admin()->status(null)->one();
        $this->assertNotNull($admin);
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        $user->setIdentity($admin);
        $this->resetVisitorFilter();
        try {
            $this->assertTrue(ABTestCraft::getInstance()->getSettings()->excludeControlPanelUsers);
            $this->complete($order);
        } finally {
            $user->setIdentity($previous);
            $this->resetVisitorFilter();
        }

        $this->assertNull($this->orderRow($test, $order));
        $this->assertSame(0, $this->buyers($test));
    }

    /**
     * R13-D3: the editor's cart is saved once they're logged in, then completed somewhere without their
     * session (a payment webhook, the control panel): still not counted
     */
    public function testAControlPanelUsersCartCompletedElsewhereIsntCounted(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->assertTrue($this->cartLinked($order));

        $admin = \craft\elements\User::find()->admin()->status(null)->one();
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        $user->setIdentity($admin);
        $this->resetVisitorFilter();
        try {
            $this->addItem($order, 5.0, 'MORE');
        } finally {
            $user->setIdentity($previous);
            $this->resetVisitorFilter();
        }
        $this->assertFalse($this->cartLinked($order), 'Unlinked once the editor saved it');

        // Completed by a webhook: no session, no cookie
        unset($_COOKIE['_abtestcraft_vid']);
        $this->complete($order);

        $this->assertNull($this->orderRow($test, $order));
        $this->assertSame(0, $this->buyers($test));
    }

    public function testConsentWithdrawnForgetsTheCartOnItsNextSave(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->assertTrue($this->cartLinked($order));

        ABTestCraft::getInstance()->getSettings()->requireConsent = true;
        $_COOKIE['_abtestcraft_consent'] = '0';
        $this->resetVisitorFilter();
        $this->addItem($order, 5.0, 'MORE');

        $this->assertFalse($this->cartLinked($order));
    }

    public function testCartsAreLinkedOnlyForVisitorsATestWouldCount(): void
    {
        // In a running test, but one that doesn't count purchases
        $test = $this->createTest(['goals' => [Goal::TYPE_ADD_TO_CART]]);
        $this->assign($test);
        $order = $this->createCart(30.0);

        $this->assertFalse($this->cartLinked($order));
    }

    /**
     * Updating a cart saves it and adds every line again: with ten lines, that doubled what a shop asks its database,
     * for a visitor who was never in a test
     */
    public function testTheCartOfSomeoneWhoWasNeverInATestCostsNothing(): void
    {
        $test = $this->createTest();
        $order = $this->createCart(30.0);
        $this->addItem($order, 5.0, 'SECOND');
        $update = function () use ($order): void {
            foreach ($order->getLineItems() as $lineItem) {
                $order->addLineItem($lineItem);
            }
            $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        };
        $this->assertSame([], Statements::ofThePlugin($update));

        // In the test, the same cart is linked to them
        $this->assign($test);
        $this->assertNotSame([], Statements::ofThePlugin($update));
        $this->assertTrue($this->cartLinked($order));
    }

    public function testAGuestWhoLogsInBeforePayingStillCounts(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        // Logging in at checkout: Commerce gives the cart to the customer and saves it
        $customer = \craft\elements\User::find()->status(null)->one();
        $this->assertNotNull($customer);
        $order->setCustomer($customer);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->assertTrue($this->cartLinked($order), 'Still linked after the customer changed');

        // …and pays offsite
        unset($_COOKIE['_abtestcraft_vid']);
        $this->complete($order);

        $this->assertNotNull($this->orderRow($test, $order));
        $this->assertSame(1, $this->buyers($test));
    }

    public function testAnOldCartRestoredAtLoginIsLinkedOnceTheVisitorChangesIt(): void
    {
        // A cart from before the visitor was in any test (another visit, or before logging in)
        $test = $this->createTest();
        $order = $this->createCart(30.0);
        $this->assertFalse($this->cartLinked($order));

        // Now in the test, they log in, Commerce brings the old cart back, and they add to it
        $this->assign($test);
        $this->addItem($order, 5.0, 'BACK');
        $this->assertTrue($this->cartLinked($order));

        unset($_COOKIE['_abtestcraft_vid']);
        $this->complete($order);

        $this->assertEquals(35, (float) $this->orderRow($test, $order)['amountNet']);
    }

    public function testTwoCartsFromOneVisitorAreTwoOrdersAndOneBuyer(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        // One cart left for later (another device or an abandoned checkout), one paid now
        $later = $this->createCart(20.0);
        $now = $this->createCart(30.0);
        $this->complete($now);
        $this->assertTrue($this->cartLinked($later), 'The other cart is still linked');

        // The abandoned cart is paid days later from a payment link, with no visitor cookie
        unset($_COOKIE['_abtestcraft_vid']);
        $this->complete($later);

        $this->assertNotNull($this->orderRow($test, $now));
        $this->assertNotNull($this->orderRow($test, $later));
        $this->assertSame(1, $this->buyers($test));
        $this->assertSame(1, $this->events($test), 'Counting per goal type: one purchase per visitor');
    }

    public function testManualGatewayOrdersCount(): void
    {
        $gateway = new \craft\commerce\gateways\Manual([
            'name' => 'ABTestCraft manual',
            'handle' => 'abtcManual' . StringHelper::randomString(6),
            'isFrontendEnabled' => true,
        ]);
        $this->assertTrue(Commerce::getInstance()->getGateways()->saveGateway($gateway));
        try {
            $test = $this->createTest();
            $this->assign($test);
            $order = $this->createCart(30.0);
            $order->gatewayId = $gateway->id;

            $this->complete($order);

            $this->assertNotNull($this->orderRow($test, $order));
            $this->assertSame(1, $this->buyers($test));
        } finally {
            Db::delete('{{%commerce_gateways}}', ['id' => $gateway->id]);
        }
    }

    // ========================================
    // Order values
    // ========================================

    public function testRevenueIsProductsAfterDiscountsWithoutTaxAndShipping(): void
    {
        $order = $this->createCart(60.0);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setAdjustments([
            $this->adjustment('discount', -6.0),
            $this->adjustment('tax', 5.4),
            $this->adjustment('shipping', 8.0),
        ]);

        $amounts = CommerceService::orderAmounts($order);

        $this->assertEquals(54, $amounts['net']);
        $this->assertEquals(67.4, $amounts['total']);
    }

    public function testIncludedTaxIsLeftOut(): void
    {
        $order = $this->createCart(60.0);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $vat = $this->adjustment('tax', 10.0);
        $vat->included = true;
        $order->setAdjustments([$vat]);

        $amounts = CommerceService::orderAmounts($order);

        $this->assertEquals(50, $amounts['net']);
        $this->assertEquals(60, $amounts['total']);
    }

    /**
     * 20% VAT included in prices and shipping: a $60 item and $12 shipping hold $10 and $2 of it. Without tax
     * and shipping that's $50, the shipping's $2 taken off once (it's in both the included tax and the
     * shipping cost)
     */
    public function testIncludedTaxOnShippingIsTakenOffOnce(): void
    {
        $order = $this->createCart(60.0);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $itemVat = $this->adjustment('tax', 10.0);
        $itemVat->included = true;
        $itemVat->sourceSnapshot = ['taxable' => 'price', 'include' => true, 'rate' => 0.2];
        $shippingVat = $this->adjustment('tax', 2.0);
        $shippingVat->included = true;
        $shippingVat->sourceSnapshot = ['taxable' => 'order_total_shipping', 'include' => true, 'rate' => 0.2];
        $order->setAdjustments([$itemVat, $shippingVat, $this->adjustment('shipping', 12.0)]);

        $amounts = CommerceService::orderAmounts($order);

        $this->assertEquals(50, $amounts['net']);
        $this->assertEquals(72, $amounts['total']);
    }

    /**
     * R13-D1: 20% VAT included, on the order total (products, discounts and shipping). A $100 item and $10
     * shipping hold $18.33 of it, $1.67 on the shipping: without tax and shipping that's $83.33
     */
    public function testIncludedTaxOnTheOrderTotalIsTakenOffShippingOnce(): void
    {
        $order = $this->createCart(100.0);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $vat = $this->adjustment('tax', 110 * 0.2 / 1.2);
        $vat->included = true;
        $vat->sourceSnapshot = ['taxable' => 'order_total_price', 'include' => true, 'rate' => 0.2];
        $order->setAdjustments([$vat, $this->adjustment('shipping', 10.0)]);

        $amounts = CommerceService::orderAmounts($order);

        $this->assertEqualsWithDelta(83.33, $amounts['net'], 0.01);
        $this->assertEquals(110, $amounts['total']);
    }

    /**
     * R14-D2: 20% VAT included in prices and on shipping, removed for a buyer abroad (or with a valid VAT ID).
     * Commerce adds the removals as discounts: -$20 on the $120 item, -$2 on the $12 shipping. Without tax and
     * shipping that's $100, as for a buyer at home; the shipping's removal isn't taken off the products
     */
    public function testIncludedTaxRemovedFromShippingIsntTakenOffTheProducts(): void
    {
        foreach (['order_total_shipping' => true, 'shipping' => false, 'price_shipping' => false, 'order_total_price' => true] as $taxable => $orderLevel) {
            $order = $this->createCart(120.0);
            $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
            $item = $order->getLineItems()[0];
            $snapshot = ['taxable' => $taxable, 'include' => true, 'rate' => 0.2];
            if (in_array($taxable, ['order_total_shipping', 'shipping'], true)) {
                $itemVat = $this->adjustment('discount', -20.0);
                $itemVat->sourceSnapshot = ['taxable' => 'price', 'include' => true, 'rate' => 0.2];
                $itemVat->setLineItem($item);
                $shippingVat = $this->adjustment('discount', -2.0);
                $shippingVat->sourceSnapshot = $snapshot;
                if (!$orderLevel) {
                    $shippingVat->setLineItem($item);
                }
                $adjustments = [$itemVat, $shippingVat];
            } else {
                $vat = $this->adjustment('discount', -22.0);
                $vat->sourceSnapshot = $snapshot;
                if (!$orderLevel) {
                    $vat->setLineItem($item);
                }
                $adjustments = [$vat];
            }
            $shipping = $this->adjustment('shipping', 12.0);
            if ($taxable === 'shipping' || $taxable === 'price_shipping') {
                $shipping->setLineItem($item);
            }
            $order->setAdjustments([...$adjustments, $shipping]);

            $amounts = CommerceService::orderAmounts($order);

            $this->assertEqualsWithDelta(100, $amounts['net'], 0.01, $taxable);
            $this->assertEquals(110, $amounts['total'], $taxable);
        }
    }

    public function testAFreeOrderIsAPurchaseWorthNothing(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(0.0);

        $this->complete($order);

        $row = $this->orderRow($test, $order);
        $this->assertNotNull($row, 'A free order (a giveaway, a 100% coupon) is still a purchase');
        $this->assertEquals(0, (float) $row['amountNet']);
        $this->assertTrue((bool) $row['countsAsPurchase']);
        $this->assertSame(1, $this->buyers($test));
    }

    public function testAnOrderOfOnlyShippingHasNoProductRevenue(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(0.0);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setAdjustments([$this->adjustment('shipping', 8.0)]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));

        $this->complete($order);

        $row = $this->orderRow($test, $order);
        $this->assertEquals(0, (float) $row['amountNet']);
        $this->assertEquals(8, (float) $row['amountTotal']);
        $this->assertSame(1, $this->buyers($test));
    }

    public function testADiscountBiggerThanTheProductsNeverMakesRevenueNegative(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        // $20 of products, a $30 voucher, $8 shipping
        $order = $this->createCart(20.0);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setAdjustments([$this->adjustment('discount', -30.0), $this->adjustment('shipping', 8.0)]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));

        $this->complete($order);

        $row = $this->orderRow($test, $order);
        $this->assertEquals(0, (float) $row['amountNet']);
        $this->assertEquals(0, (float) $row['amountTotal']);
        $this->assertSame(1, $this->buyers($test));
    }

    public function testTheBiggestOrderCommerceCanStoreIsRecordedInFull(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        // Commerce's own columns hold 10 digits before the decimal point (a large order in yen or rupiah)
        $order = $this->createCart(9999999999.99);

        $this->complete($order);

        $row = $this->orderRow($test, $order);
        $this->assertNotNull($row);
        $this->assertEquals(9999999999.99, (float) $row['amountNet']);
    }

    // ========================================
    // Refunds
    // ========================================

    public function testRefundsReduceTheOrdersValueByTheSameShare(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        // $5 of the $30 is tax and shipping
        $order = $this->createCart(25.0);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setAdjustments([$this->adjustment('tax', 2.0), $this->adjustment('shipping', 3.0)]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->complete($order);
        $this->assertEquals(25, (float) $this->orderRow($test, $order)['amountNet']);

        $this->commerce->recordRefund($this->refund($order, 10.0));

        $row = $this->orderRow($test, $order);
        $this->assertEquals(10, (float) $row['refundedTotal']);
        $this->assertEqualsWithDelta(8.3333, (float) $row['refundedNet'], 0.0001);
        $this->assertTrue((bool) $row['countsAsPurchase'], 'The purchase still counts');
        $this->assertSame(1, $this->buyers($test));
    }

    public function testRefundsNeverTakeAnOrderBelowZero(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        $this->commerce->recordRefund($this->refund($order, 20.0));
        $this->commerce->recordRefund($this->refund($order, 20.0));

        $row = $this->orderRow($test, $order);
        $this->assertEquals(30, (float) $row['refundedTotal']);
        $this->assertEquals(30, (float) $row['refundedNet']);
    }

    public function testRefundsUseTheStoreCurrencyAmount(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        // Paid in another currency: the refund transaction's own amount is the store's
        $this->commerce->recordRefund($this->refund($order, 10.0, 'success', 9.1, 'EUR'));

        $this->assertEquals(10, (float) $this->orderRow($test, $order)['refundedTotal']);
    }

    public function testARefundIsCountedOnceThoughBothEventsFire(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        // Saving the transaction counts it; Commerce's refund event follows
        $refund = $this->refund($order, 10.0);
        $this->assertEquals(10, (float) $this->orderRow($test, $order)['refundedTotal']);
        $this->commerce->recordRefund($refund);

        $this->assertEquals(10, (float) $this->orderRow($test, $order)['refundedTotal']);
    }

    public function testARefundThatSucceedsLaterCounts(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        $this->refund($order, 10.0, 'processing');
        $this->assertEquals(0, (float) $this->orderRow($test, $order)['refundedTotal']);

        // The gateway's webhook: it went through
        $this->refund($order, 10.0);
        $this->assertEquals(10, (float) $this->orderRow($test, $order)['refundedTotal']);
    }

    /**
     * R15-J3-3: when counting the purchase failed (its tables locked), the order still made its visitor a buyer in
     * the revenue results, though not in the Purchases goal, for good. Now neither, until the order's next save
     * counts it.
     */
    public function testAPurchaseThatFailedToCountIsCountedOnTheOrdersNextSave(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        $plugin = ABTestCraft::getInstance();
        $tracking = $plugin->get('tracking');
        $plugin->set('tracking', new class extends TrackingService {
            public function recordVisitorConversion(
                \livehand\abtestcraft\models\Test $test,
                \livehand\abtestcraft\records\VisitorRecord $visitorRecord,
                string $conversionType,
                ?int $goalId = null,
                ?\DateTime $date = null,
                bool $checkLater = false,
            ): bool {
                return false; // as when its tables are locked
            }
        });
        try {
            $this->complete($order);
        } finally {
            $plugin->set('tracking', $tracking);
        }
        $row = $this->orderRow($test, $order);
        $this->assertNotNull($row, 'The order is recorded');
        $this->assertFalse((bool) $row['countsAsPurchase'], 'Not a buyer while the purchase isn\'t counted');
        $this->assertSame(0, $this->buyers($test));

        $this->assertTrue(Craft::$app->getElements()->saveElement($order));
        $this->assertTrue((bool) $this->orderRow($test, $order)['countsAsPurchase']);
        $this->assertSame(1, $this->buyers($test), 'Counted on its next save');
        $this->assertTrue(Craft::$app->getElements()->saveElement($order));
        $this->assertSame(1, $this->buyers($test), 'Once');
    }

    public function testEditingACompletedOrderFollowsItsNewValue(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        // Another item added in the control panel after it completed
        $this->addItem($order, 15.0, 'ABTC-EDIT');

        $row = $this->orderRow($test, $order);
        $this->assertEquals(45, (float) $row['amountTotal']);
        $this->assertEquals(45, (float) $row['amountNet']);
        $this->assertTrue((bool) $row['countsAsPurchase']);
        $this->assertSame(1, $this->buyers($test), 'Still one buyer');
    }

    public function testAnEditedOrderKeepsItsRefundsButNeverMoreThanItsValue(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->addItem($order, 20.0, 'ABTC-SECOND');
        $this->complete($order);
        $this->refund($order, 25.0);

        // Up: the refund stays
        $this->addItem($order, 10.0, 'ABTC-THIRD');
        $row = $this->orderRow($test, $order);
        $this->assertEquals(60, (float) $row['amountTotal']);
        $this->assertEquals(25, (float) $row['refundedTotal']);

        // Down below what was refunded: nothing left, never below zero
        foreach ($order->getLineItems() as $lineItem) {
            if ((float) $lineItem->price !== 10.0) {
                $order->removeLineItem($lineItem);
            }
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $row = $this->orderRow($test, $order);
        $this->assertEquals(10, (float) $row['amountTotal']);
        $this->assertEquals(10, (float) $row['refundedTotal']);
        $this->assertEquals(10, (float) $row['refundedNet']);
    }

    /**
     * R14-D1: an item out of stock is taken off a paid order, then its money refunded. The refund only gives back
     * what was paid too much: the order is worth its new value. A refund beyond that comes off as usual
     */
    public function testARefundOfWhatWasPaidTooMuchLeavesTheOrdersValue(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(70.0);
        $this->addItem($order, 30.0, 'ABTC-GONE');
        $this->complete($order);
        $this->pay($order, 100.0);

        foreach ($order->getLineItems() as $lineItem) {
            if ((float) $lineItem->price === 30.0) {
                $order->removeLineItem($lineItem);
            }
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->refund($order, 30.0);

        $row = $this->orderRow($test, $order);
        $this->assertEquals(70, (float) $row['amountTotal']);
        $this->assertEquals(0, (float) $row['refundedTotal'], 'Only what was paid too much was given back');

        $this->refund($order, 20.0);
        $this->assertEquals(20, (float) $this->orderRow($test, $order)['refundedTotal'], 'A real refund counts');
    }

    /**
     * R14-D1: the same, the other way round (refunded, then edited), and a payment taken twice then refunded
     */
    public function testARefundBeforeTheEditOrOfADuplicatePaymentLeavesTheOrdersValue(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(70.0);
        $this->addItem($order, 30.0, 'ABTC-GONE');
        $this->complete($order);
        $this->pay($order, 100.0);
        $this->refund($order, 30.0);
        $this->assertEquals(30, (float) $this->orderRow($test, $order)['refundedTotal'], 'Before the edit: a refund');

        foreach ($order->getLineItems() as $lineItem) {
            if ((float) $lineItem->price === 30.0) {
                $order->removeLineItem($lineItem);
            }
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $row = $this->orderRow($test, $order);
        $this->assertEquals(70, (float) $row['amountTotal']);
        $this->assertEquals(0, (float) $row['refundedTotal'], 'After it: what was paid too much');

        $twice = $this->createCart(100.0);
        $this->complete($twice);
        $this->pay($twice, 100.0);
        $this->pay($twice, 100.0);
        $this->refund($twice, 100.0);
        $this->assertEquals(0, (float) $this->orderRow($test, $twice)['refundedTotal'], 'The second payment, given back');
    }

    public function testEditsAfterTheTestEndedAreIgnored(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $toEnd = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($toEnd), json_encode($toEnd->getErrors()));

        $this->addItem($order, 15.0, 'ABTC-LATE');

        $row = (new Query())->from(CommerceService::ORDERS_TABLE)->where(['testId' => $test->id])->one();
        $this->assertEquals(30, (float) $row['amountTotal'], 'Its results are final');
    }

    public function testAnEditReachesEveryRunningTestButNotASwitchedOffVariant(): void
    {
        $first = $this->createTest();
        $second = $this->createTest();
        $this->assign($first, 'control');
        $this->assign($second, 'variant');
        $order = $this->createCart(30.0);
        $this->complete($order);
        // The guardrail switches off the second test's variant: its results stay as they were
        Db::update('{{%abtestcraft_variants}}', ['disabledAt' => Db::prepareDateForDb(new DateTime())], ['testId' => $second->id]);

        $this->addItem($order, 15.0, 'ABTC-BOTH');

        $this->assertEquals(45, (float) $this->orderRow($first, $order)['amountTotal']);
        $this->assertEquals(30, (float) $this->orderRow($second, $order)['amountTotal']);
    }

    /**
     * R16-G1: ticking a status under "Don't count orders with these statuses" (or unticking it) while a test runs
     * left orders already in that status as they were: the results didn't follow the setting
     */
    public function testChangingTheExcludedStatusesRechecksOrdersAlreadyInTests(): void
    {
        $cancelled = $this->createStatus();
        $test = $this->createTest();
        $ended = $this->createTest();
        $this->assign($test);
        $this->assign($ended);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $this->changeStatus($order, $cancelled);
        $this->assertFalse((bool) $this->orderRow($test, $order)['excluded'], 'Nothing ticked yet: it counts');
        $this->assertSame(1, $this->buyers($test));
        Db::update('{{%abtestcraft_tests}}', ['status' => Test::STATUS_COMPLETED], ['id' => $ended->id]);

        $plugin = ABTestCraft::getInstance();
        $plugins = Craft::$app->getPlugins();
        $original = $plugin->getSettings()->excludedOrderStatuses;
        try {
            // As the settings page saves it
            $this->assertTrue($plugins->savePluginSettings($plugin, ['excludedOrderStatuses' => [$cancelled->uid]]));
            $this->runQueuedRecheck();
            $this->assertTrue((bool) $this->orderRow($test, $order)['excluded'], 'Ticked: it stops counting');
            $this->assertSame(0, $this->buyers($test));
            $this->assertFalse((bool) $this->orderRow($ended, $order)['excluded'], 'An ended test keeps its results');
            $this->assertSame(1, $this->buyers($ended));

            $this->assertTrue($plugins->savePluginSettings($plugin, ['excludedOrderStatuses' => []]));
            $this->runQueuedRecheck();
            $this->assertFalse((bool) $this->orderRow($test, $order)['excluded'], 'Unticked: it counts again');
            $this->assertSame(1, $this->buyers($test));

            // As a deploy reports it: the whole plugin's config (the queued job runs with the new settings)
            $plugin->getSettings()->excludedOrderStatuses = [$cancelled->uid];
            Craft::$app->getProjectConfig()->trigger(\craft\services\ProjectConfig::EVENT_UPDATE_ITEM, new \craft\events\ConfigEvent([
                'path' => 'plugins.abtestcraft',
                'oldValue' => ['enabled' => true, 'settings' => ['excludedOrderStatuses' => []]],
                'newValue' => ['enabled' => true, 'settings' => ['excludedOrderStatuses' => [$cancelled->uid]]],
            ]));
            $this->runQueuedRecheck();
            $this->assertTrue((bool) $this->orderRow($test, $order)['excluded'], 'Deployed: it stops counting');
        } finally {
            $plugins->savePluginSettings($plugin, ['excludedOrderStatuses' => $original]);
        }
    }

    public function testAnOrderEditedWhileCancelledCountsAtItsNewValueWhenRestored(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $this->changeStatus($order, $cancelled);

        $this->addItem($order, 15.0, 'ABTC-CANCELLED');
        $row = $this->orderRow($test, $order);
        $this->assertEquals(45, (float) $row['amountTotal']);
        $this->assertTrue((bool) $row['excluded'], 'Still not counted');
        $this->assertSame(0, $this->buyers($test));

        $this->changeStatus($order, Commerce::getInstance()->getOrderStatuses()->getDefaultOrderStatus($order->storeId));
        $this->assertSame(1, $this->buyers($test));
        $this->assertEquals(45, (float) $this->orderRow($test, $order)['amountTotal']);
    }

    public function testEditedDiscountsTaxAndShippingAreSplitAsAtCompletion(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(60.0);
        $this->complete($order);

        // A discount, tax and shipping added by hand in the control panel
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setAdjustments([
            $this->adjustment('discount', -6.0),
            $this->adjustment('tax', 5.4),
            $this->adjustment('shipping', 8.0),
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));

        $row = $this->orderRow($test, $order);
        $this->assertEquals(54, (float) $row['amountNet']);
        $this->assertEquals(67.4, (float) $row['amountTotal']);
    }

    public function testAnEditChangesTheRevenueResults(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $before = ABTestCraft::getInstance()->stats->getTestStats($test)['revenue']['versions']['variant']['revenue'];

        $this->addItem($order, 15.0, 'ABTC-RESULTS');

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $after = ABTestCraft::getInstance()->stats->getTestStats($test)['revenue']['versions']['variant']['revenue'];
        $this->assertEquals(30, $before);
        $this->assertEquals(45, $after);
    }

    public function testSavingAnUnchangedOrderWritesNothing(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $old = '2020-01-01 00:00:00';
        Db::update(CommerceService::ORDERS_TABLE, ['dateUpdated' => $old], ['testId' => $test->id], [], false);

        // As Commerce does after payments, status changes and webhooks
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $fresh = Commerce::getInstance()->getOrders()->getOrderById((int) $order->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($fresh, false));

        $this->assertStringStartsWith('2020-01-01', (string) $this->orderRow($test, $order)['dateUpdated']);
    }

    public function testFailedRefundsAndEndedTestsAreIgnored(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        $this->commerce->recordRefund($this->refund($order, 10.0, 'failed'));
        $this->assertEquals(0, (float) $this->orderRow($test, $order)['refundedTotal']);

        // Ended: the order link is cleared, so later refunds can't find it
        $toEnd = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($toEnd), json_encode($toEnd->getErrors()));
        $this->commerce->recordRefund($this->refund($order, 10.0));
        $row = (new Query())->from(CommerceService::ORDERS_TABLE)->where(['testId' => $test->id])->one();
        $this->assertNull($row['orderId'], 'No link to the order once the test ends');
        $this->assertEquals(0, (float) $row['refundedTotal']);
        $this->assertEquals(30, (float) $row['amountNet'], 'The amounts stay');
    }

    // ========================================
    // Statuses that don't count
    // ========================================

    public function testCancellingTheOnlyOrderTakesBackTheBuyer(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $this->assertSame(1, $this->buyers($test));
        $this->assertSame(1, $this->events($test));

        $this->changeStatus($order, $cancelled);

        $row = $this->orderRow($test, $order);
        $this->assertSame(0, $this->events($test), 'Out of the "all events" total too');
        $this->assertTrue((bool) $row['excluded']);
        $this->assertFalse((bool) $row['countsAsPurchase']);
        $this->assertSame(0, $this->buyers($test));
        $this->assertSame(0, $this->buyers($test, TrackingService::ANY_GOAL));
        $this->assertSame(0, $this->segmentBuyers($test));

        // Moving back out counts it again
        $this->changeStatus($order, Commerce::getInstance()->getOrderStatuses()->getDefaultOrderStatus($order->storeId));
        $row = $this->orderRow($test, $order);
        $this->assertFalse((bool) $row['excluded']);
        $this->assertTrue((bool) $row['countsAsPurchase']);
        $this->assertSame(1, $this->buyers($test));
        $this->assertSame(1, $this->buyers($test, TrackingService::ANY_GOAL));
        $this->assertSame(1, $this->events($test), 'Counted once, not twice');
    }

    /** That someone was missed when they came isn't a goal. And it's still so without their order. */
    public function testCancellingTheOnlyOrderOfSomeoneWhoWasMissedTakesBackTheBuyer(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest();
        [$cookie, $value] = ABTestCraft::getInstance()->assignment->cookieOf($test, 'variant');
        $_COOKIE = ['_abtestcraft_vid' => $this->visitorId, $cookie => $value] + $_COOKIE;
        $order = $this->createCart(30.0);
        try {
            $this->complete($order);
        } finally {
            unset($_COOKIE[$cookie]);
        }
        $counts = fn(): array => [
            $this->buyers($test),
            $this->buyers($test, TrackingService::ANY_GOAL),
            ABTestCraft::getInstance()->stats->getSummaryStats($test)['missedVisitors']['variant'],
        ];
        $this->assertSame([1, 1, 1], $counts());

        $this->changeStatus($order, $cancelled);

        $this->assertSame([0, 0, 1], $counts());
    }

    /**
     * R11-C2: a paused test hasn't ended. A refund or a cancellation made
     * while it's paused applies (it happens once, so it was lost for good).
     */
    public function testRefundsAndCancellationsWhileAPausedTestStillApply(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest();
        $this->assign($test);
        $refunded = $this->createCart(30.0);
        $this->complete($refunded);
        $this->resetVisitorFilter();
        $other = $this->createCart(20.0);
        $this->complete($other);
        $this->assertNotNull($this->orderRow($test, $other));

        $this->assertTrue(ABTestCraft::getInstance()->tests->pauseTest(ABTestCraft::getInstance()->tests->getTestById((int) $test->id)));
        $this->commerce->recordRefund($this->refund($refunded, 30.0));
        $this->changeStatus($other, $cancelled);

        $this->assertEquals(30, (float) $this->orderRow($test, $refunded)['refundedTotal'], 'Refund applied');
        $this->assertTrue((bool) $this->orderRow($test, $other)['excluded'], 'Cancellation applied');
        $this->assertSame(1, $this->buyers($test), 'One buyer left (the refunded order still counts as a purchase)');
    }

    /**
     * R13-D2: a test in the trash can be restored and resumed. A refund or a
     * cancellation made meanwhile still applies.
     */
    public function testRefundsAndCancellationsWhileATestIsInTheTrashStillApply(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest();
        $this->assign($test);
        $refunded = $this->createCart(30.0);
        $this->complete($refunded);
        $this->resetVisitorFilter();
        $other = $this->createCart(20.0);
        $this->complete($other);

        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->deleteTest($tests->getTestById((int) $test->id)), 'Moved to the trash');
        $this->commerce->recordRefund($this->refund($refunded, 30.0));
        $this->changeStatus($other, $cancelled);
        $this->assertTrue($tests->restoreTest($tests->getTestById((int) $test->id)));

        $this->assertEquals(30, (float) $this->orderRow($test, $refunded)['refundedTotal'], 'Refund applied');
        $this->assertTrue((bool) $this->orderRow($test, $other)['excluded'], 'Cancellation applied');
    }

    public function testCancellingAndRestoringCountsEachOrderOnceWhenEveryConversionCounts(): void
    {
        ABTestCraft::getInstance()->getSettings()->conversionCountingMode = Settings::COUNTING_UNLIMITED;
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest();
        $this->assign($test);
        $first = $this->createCart(30.0);
        $this->complete($first);
        $second = $this->createCart(20.0);
        $this->complete($second);
        $this->assertSame(2, $this->events($test));

        $this->changeStatus($first, $cancelled);
        $this->assertSame(1, $this->events($test));
        $this->assertSame(1, $this->buyers($test), 'The other order keeps them a buyer');

        $this->changeStatus($first, Commerce::getInstance()->getOrderStatuses()->getDefaultOrderStatus($first->storeId));
        $this->assertSame(2, $this->events($test));
        $this->assertSame(1, $this->buyers($test));
    }

    public function testAnotherCountedOrderKeepsTheVisitorABuyer(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest();
        $this->assign($test);
        $first = $this->createCart(30.0);
        $this->complete($first);
        $second = $this->createCart(20.0);
        $this->complete($second);

        $this->changeStatus($first, $cancelled);

        $this->assertFalse((bool) $this->orderRow($test, $first)['countsAsPurchase']);
        $this->assertTrue((bool) $this->orderRow($test, $second)['countsAsPurchase']);
        $this->assertSame(1, $this->buyers($test));
    }

    public function testCancellingKeepsAnyGoalWhenTheVisitorHadAnotherGoal(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $test = $this->createTest(['goals' => [Goal::TYPE_PURCHASE, Goal::TYPE_PHONE]]);
        $visitor = $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        ABTestCraft::getInstance()->tracking->recordVisitorConversion($test, $visitor, Goal::TYPE_PHONE);

        $this->changeStatus($order, $cancelled);

        $this->assertSame(0, $this->buyers($test));
        $this->assertSame(1, $this->buyers($test, TrackingService::ANY_GOAL));
    }

    public function testAnOrderWhoseDefaultStatusIsExcludedNeverCounts(): void
    {
        $default = Commerce::getInstance()->getOrderStatuses()->getDefaultOrderStatus(
            Commerce::getInstance()->getStores()->getPrimaryStore()->id
        );
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$default->uid];
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        $this->complete($order);

        $row = $this->orderRow($test, $order);
        $this->assertTrue((bool) $row['excluded']);
        $this->assertFalse((bool) $row['countsAsPurchase']);
        $this->assertSame(0, $this->buyers($test));
    }

    // ========================================
    // Added to cart
    // ========================================

    public function testAddedToCartCountsOncePerVisitor(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_ADD_TO_CART]]);
        $this->assign($test);

        $order = $this->createCart(30.0);
        $this->addItem($order, 15.0, 'ABTC-SECOND');

        $this->assertSame(1, $this->buyers($test, Goal::TYPE_ADD_TO_CART));
    }

    /**
     * R17-K1: counting ran inside the cart's save transaction, so a conflict with a page view counting at the same
     * moment failed the save. Counting waits for the save to commit, and a save that's rolled back counts nothing.
     */
    public function testCountingWaitsForTheCartsSaveToCommit(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_ADD_TO_CART]]);
        $this->assign($test);
        $db = Craft::$app->getDb();

        $transaction = $db->beginTransaction();
        $order = $this->createCart(30.0);
        $this->assertSame(0, $this->buyers($test, Goal::TYPE_ADD_TO_CART), 'Not counted inside the transaction');
        $transaction->commit();
        $this->assertSame(1, $this->buyers($test, Goal::TYPE_ADD_TO_CART), 'Counted once it committed');

        $other = $this->createTest(['goals' => [Goal::TYPE_ADD_TO_CART]]);
        $this->visitorId = StringHelper::UUID();
        $this->assign($other);
        $transaction = $db->beginTransaction();
        $this->createCart(30.0);
        $transaction->rollBack();
        $this->orders = array_filter($this->orders, fn(Order $o) => $o === $order);
        $this->assertSame(0, $this->buyers($other, Goal::TYPE_ADD_TO_CART), 'Rolled back: nothing counted');

        // Later work in the same request still counts
        $this->visitorId = StringHelper::UUID();
        $this->assign($other);
        $this->createCart(30.0);
        $this->assertSame(1, $this->buyers($other, Goal::TYPE_ADD_TO_CART));
    }

    /**
     * R17-K1 as found: on MariaDB 11.6 and later (innodb_snapshot_isolation on by default), updating today's stats
     * row inside the cart's save after a page view had updated it failed with "Record has changed since last read",
     * and MariaDB rolled back the whole save: add to cart failed. Only MariaDB with snapshot isolation can show it.
     */
    public function testAnAddToCartSurvivesASnapshotIsolationConflict(): void
    {
        $db = Craft::$app->getDb();
        // (MySQL has no such setting: asking for it is an error there)
        $snapshot = $db->getIsMysql()
            ? ($db->createCommand("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->queryOne() ?: [])['Value'] ?? ''
            : '';
        $snapshot = strtoupper((string) $snapshot) === 'ON';
        if (!$snapshot) {
            $this->addToAssertionCount(1); // nothing to see on this database

            return;
        }
        $test = $this->createTest(['goals' => [Goal::TYPE_ADD_TO_CART]]);
        $this->assign($test);
        $this->createCart(30.0); // today's stats rows exist
        $this->visitorId = StringHelper::UUID();
        $this->assign($test);

        $transaction = $db->beginTransaction();
        try {
            (new Query())->from('{{%abtestcraft_daily_stats}}')->where(['testId' => $test->id])->all(); // its snapshot
            // A page view counts meanwhile
            $other = new \PDO($db->dsn, $db->username, $db->password);
            $table = $db->quoteTableName($db->getSchema()->getRawTableName('{{%abtestcraft_daily_stats}}'));
            $other->exec("UPDATE $table SET impressions = impressions + 1 WHERE testId = " . (int) $test->id);
            $this->createCart(30.0);
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $e;
        }
        $this->assertSame(2, $this->buyers($test, Goal::TYPE_ADD_TO_CART));
    }

    /**
     * R11-C1: Commerce's "update cart" form puts every line item back in the
     * cart (the same event as an add), so changing a quantity, removing
     * another item or entering a coupon counted as an add. Only a new item or
     * a higher quantity counts, once the cart is saved.
     */
    public function testOnlyRealAddsCountNotCartUpdates(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_ADD_TO_CART]]);
        // In the cart before the visitor was in the test
        $order = $this->createCart(30.0);
        $this->assign($test);

        $lineItem = $order->getLineItems()[0];
        $lineItem->qty = 1;
        $order->addLineItem($lineItem);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->assertSame(0, $this->buyers($test, Goal::TYPE_ADD_TO_CART), 'Updated, nothing added');

        // A higher quantity is an add, but only once the cart is saved
        $lineItem->qty = 3;
        $order->addLineItem($lineItem);
        $this->assertSame(0, $this->buyers($test, Goal::TYPE_ADD_TO_CART), 'Not saved (refused) yet');
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->assertSame(1, $this->buyers($test, Goal::TYPE_ADD_TO_CART), 'More of it: added');
    }

    public function testCommerceGoalsCantBeReportedByTheBrowser(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_PURCHASE, Goal::TYPE_ADD_TO_CART]]);
        $this->assign($test);

        $this->assertSame([], ABTestCraft::getInstance()->goals->getGoalsJsConfig((int) $test->id));
    }

    // ========================================
    // Forgetting
    // ========================================

    public function testADeletedOrderKeepsItsAmountsWithoutTheLink(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        Craft::$app->getElements()->deleteElement($order);

        $row = (new Query())->from(CommerceService::ORDERS_TABLE)->where(['testId' => $test->id])->one();
        $this->assertNull($row['orderId']);
        $this->assertEquals(30, (float) $row['amountNet']);
    }

    public function testOldCartLinksAreCleanedUp(): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        $old = Db::prepareDateForDb(new DateTime('-91 days'));
        foreach ([[900000001, $old], [900000002, $now]] as [$orderId, $date]) {
            Db::insert(CommerceService::CARTS_TABLE, [
                'orderId' => $orderId, 'visitorId' => $this->visitorId,
                'dateCreated' => $date, 'dateUpdated' => $date, 'uid' => StringHelper::UUID(),
            ]);
        }

        $this->commerce->deleteStaleCartLinks();

        $left = (new Query())->select(['orderId'])->from(CommerceService::CARTS_TABLE)
            ->where(['visitorId' => $this->visitorId])->column();
        $this->assertSame([900000002], array_map('intval', $left));
    }

    public function testDeletingATestDeletesItsOrders(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);

        TestRecord::deleteAll(['id' => $test->id]);

        $this->assertFalse((new Query())->from(CommerceService::ORDERS_TABLE)->where(['testId' => $test->id])->exists());
    }

    // ========================================
    // Never breaking checkout
    // ========================================

    public function testAFailureInsideAHandlerDoesntBreakTheOrder(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        // Break the plugin's table for a moment
        $db = Craft::$app->getDb();
        $db->createCommand()->renameTable(CommerceService::ORDERS_TABLE, '{{%abtestcraft_orders_away}}')->execute();
        try {
            $this->assertTrue($order->markAsComplete());
        } finally {
            $db->createCommand()->renameTable('{{%abtestcraft_orders_away}}', CommerceService::ORDERS_TABLE)->execute();
        }
        $this->assertTrue($order->isCompleted);
    }

    /**
     * R18-O1: a visitor's browser runs the queue (Craft's default), in a site request with their cookies. An order a
     * payment plugin's job completed was credited to them, and a cart saved in a job became theirs.
     */
    public function testAQueueJobInAVisitorsRequestIsntThatVisitorsDoing(): void
    {
        $buyersTest = $this->createTest();
        $this->assign($buyersTest);
        $order = $this->createCart(30.0);
        $nobodys = $this->createOrderWithoutAVisitor();

        $buyer = $this->visitorId;
        $this->visitorId = StringHelper::UUID();
        $runnersTest = $this->createTest(['goals' => [Goal::TYPE_PURCHASE, Goal::TYPE_ADD_TO_CART]]);
        $this->assign($runnersTest);

        $this->inAQueueJob(function () use ($order, $nobodys) {
            $this->addItem($order, 10.0, 'ABTC-JOB');
            $this->complete($order);
            $this->complete($nobodys);
        });

        $this->assertSame($buyer, $this->orderRow($buyersTest, $order)['visitorId'] ?? null, 'The buyer\'s');
        $this->assertNull($this->orderRow($runnersTest, $order));
        $this->assertNull($this->orderRow($runnersTest, $nobodys), 'Not credited to whoever runs the queue');
        $this->assertSame(0, $this->buyers($runnersTest, Goal::TYPE_ADD_TO_CART));

        // Afterwards the request is the visitor's own again
        $own = $this->createCart(12.0);
        $this->complete($own);
        $this->assertSame($this->visitorId, $this->orderRow($runnersTest, $own)['visitorId'] ?? null);
        Db::delete(CommerceService::CARTS_TABLE, ['visitorId' => $buyer]);
    }

    /**
     * R18-O2: code that tries each order in a transaction of its own, inside a bigger one, undoes only that part when
     * it fails. No event tells, and the undone work was still counted after the bigger one committed.
     */
    public function testWorkUndoneInsideABiggerTransactionIsntCounted(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_PURCHASE, Goal::TYPE_ADD_TO_CART]]);
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $db = Craft::$app->getDb();
        $undone = function (callable $work) use ($db) {
            $outer = $db->beginTransaction();
            $inner = $db->beginTransaction();
            $work();
            $inner->rollBack();
            $outer->commit();
        };

        $empty = $this->createOrderWithoutAVisitor(false);
        $this->assign($test);
        $undone(fn() => $this->addItem($empty, 30.0, 'ABTC-UNDONE'));
        $this->assertSame(0, $this->buyers($test, Goal::TYPE_ADD_TO_CART), 'An add to cart that never happened');

        $order = $this->createCart(30.0);
        $undone(fn() => $this->complete($order));
        $this->assertNull($this->orderRow($test, $order), 'An order that isn\'t complete');

        $order = $this->createCart(30.0);
        $this->complete($order);
        $edited = Commerce::getInstance()->getOrders()->getOrderById((int) $order->id);
        $undone(fn() => $this->addItem($edited, 70.0, 'ABTC-UNDONE'));
        $this->assertEqualsWithDelta(30.0, (float) $this->orderRow($test, $order)['amountNet'], 0.001, 'An edit');
        $moved = Commerce::getInstance()->getOrders()->getOrderById((int) $order->id);
        $undone(fn() => $this->changeStatus($moved, $cancelled));
        $this->assertFalse((bool) $this->orderRow($test, $order)['excluded'], 'A cancellation');
        $this->assertSame(1, $this->buyers($test));
    }

    /**
     * R18-O3, R18-JE1: counted from the order as it is now, not as it was in the request or job that counts it
     */
    public function testAnOrderIsJudgedByItsStatusNow(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $order = $this->createCart(30.0);
        $this->complete($order);
        $default = (int) $order->orderStatusId;

        // Someone else restores the order between this cancellation and its counting
        $db = Craft::$app->getDb();
        $other = new \PDO($db->dsn, $db->username, $db->password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $restore = fn() => $other->exec($db->quoteSql(
            "UPDATE {{%commerce_orders}} SET [[orderStatusId]] = $default WHERE [[id]] = {$order->id}"
        ));
        $db->on(\yii\db\Connection::EVENT_COMMIT_TRANSACTION, $restore, null, false);
        $transaction = $db->beginTransaction();
        try {
            $this->changeStatus($order, $cancelled);
            $transaction->commit();
        } finally {
            $db->off(\yii\db\Connection::EVENT_COMMIT_TRANSACTION, $restore);
        }
        $this->assertFalse((bool) $this->orderRow($test, $order)['excluded']);
        $this->assertSame(1, $this->buyers($test));
    }

    /**
     * R18-O4: a status change that was never recorded (Commerce fires no event when the order's customer was deleted,
     * or the plugin's table was locked) stayed wrong for good
     */
    public function testAMissedCancellationIsPutRightOnTheOrdersNextSave(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        $order = $this->createCart(30.0);
        $this->complete($order);
        $this->assertSame(1, $this->buyers($test));

        Db::update('{{%commerce_orders}}', ['orderStatusId' => $cancelled->id], ['id' => $order->id], [], false);
        $fresh = Commerce::getInstance()->getOrders()->getOrderById((int) $order->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($fresh, false));

        $this->assertTrue((bool) $this->orderRow($test, $order)['excluded']);
        $this->assertSame(0, $this->buyers($test));
    }

    /**
     * R18-O6: completed in a transaction in someone else's request, the order counted for its buyer and then for them
     */
    public function testAnOrderCompletedInSomeoneElsesRequestCountsOnlyForItsBuyer(): void
    {
        $buyersTest = $this->createTest();
        $this->assign($buyersTest);
        $order = $this->createCart(30.0);
        $buyer = $this->visitorId;
        $this->visitorId = StringHelper::UUID();
        $othersTest = $this->createTest();
        $this->assign($othersTest);

        $transaction = Craft::$app->getDb()->beginTransaction();
        $this->complete($order);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $transaction->commit();

        $this->assertSame($buyer, $this->orderRow($buyersTest, $order)['visitorId'] ?? null);
        $this->assertNull($this->orderRow($othersTest, $order));
        $this->assertSame(0, $this->buyers($othersTest));
    }

    /**
     * R18-O7: what the plugin remembers within a process (a worker runs many jobs) doesn't outlive a failure
     */
    public function testAFailureElsewhereDoesntStopLaterCounting(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $throws = fn() => throw new \RuntimeException('R18 test: another plugin\'s listener');
        Event::on(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, $throws, null, false);
        try {
            $order->markAsComplete();
            $this->fail('The listener threw');
        } catch (\RuntimeException) {
        } finally {
            Event::off(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, $throws);
        }
        $fresh = Commerce::getInstance()->getOrders()->getOrderById((int) $order->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($fresh, false));
        $this->assertNotNull($this->orderRow($test, $order), 'Counted on its next save in the same process');

        // A cart link that was rolled back with its transaction is written again
        $cart = $this->createCart(12.0);
        Db::delete(CommerceService::CARTS_TABLE, ['orderId' => $cart->id]);
        Craft::$app->getDb()->beginTransaction()->rollBack();
        $this->assertTrue(Craft::$app->getElements()->saveElement($cart, false));
        $this->assertTrue($this->cartLinked($cart));
    }

    /**
     * R19-JI-F1: staff finish a customer's order in the control panel with no gateway chosen, and Commerce gives it
     * the first enabled one. When that was Dummy the order wasn't counted, though nothing was paid with it.
     */
    public function testAnOrderStaffFinishCountsThoughItsGatewayIsDummy(): void
    {
        $dummy = null;
        foreach (Commerce::getInstance()->getGateways()->getAllGateways() as $gateway) {
            $dummy = $gateway instanceof \craft\commerce\gateways\Dummy ? $gateway : $dummy;
        }
        if ($dummy === null) {
            $this->markTestIncomplete('No Dummy gateway on this site');
        }
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $order->gatewayId = $dummy->id;
        $paid = $this->createCart(40.0);
        $paid->gatewayId = $dummy->id;

        // (a job is as little the visitor's own request as the control panel is)
        $this->inAQueueJob(function () use ($order, $paid, $dummy) {
            $this->complete($order);
            $transaction = new Transaction();
            $transaction->orderId = (int) $paid->id;
            $transaction->gatewayId = (int) $dummy->id;
            $transaction->type = 'purchase';
            $transaction->status = 'success';
            $transaction->amount = $transaction->paymentAmount = 40.0;
            $transaction->currency = $transaction->paymentCurrency = $paid->currency;
            $transaction->paymentRate = 1;
            $this->assertTrue(Commerce::getInstance()->getTransactions()->saveTransaction($transaction));
            $fresh = Commerce::getInstance()->getOrders()->getOrderById((int) $paid->id);
            if (!$fresh->isCompleted) {
                $this->complete($fresh);
            }
        });

        $this->assertNotNull($this->orderRow($test, $order), 'Finished by staff: counted');
        $this->assertNull($this->orderRow($test, $paid), 'Paid with Dummy: a test purchase');
    }

    /**
     * R19-JI-F2: staff who were once visitors in a test opened a customer's cart link, and the customer's link to
     * their own order was deleted: the purchase was never counted.
     */
    public function testStaffSavingACustomersCartLeaveItTheCustomers(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $customer = $this->visitorId;

        $admin = \craft\elements\User::find()->admin()->status(null)->one();
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        $user->setIdentity($admin);
        $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID();
        $this->resetVisitorFilter();
        try {
            $this->addItem($order, 5.0, 'STAFF');
        } finally {
            $user->setIdentity($previous);
            $this->resetVisitorFilter();
        }
        $this->assertTrue($this->cartLinked($order), 'Still the customer\'s');

        unset($_COOKIE['_abtestcraft_vid']);
        $this->complete($order);
        $this->assertSame($customer, $this->orderRow($test, $order)['visitorId'] ?? null);
    }

    /**
     * R19-JI-F3: the save of an order's completion was undone (a deadlock), and the order was saved again as
     * completed without Commerce's completion: not counted until the save after that one.
     */
    public function testACompletionUndoneByTheDatabaseIsCountedByTheNextSave(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        $order->trigger(Order::EVENT_BEFORE_COMPLETE_ORDER, new Event());
        Craft::$app->getDb()->beginTransaction()->rollBack();
        $order->isCompleted = true;
        $order->dateOrdered = new DateTime();
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));

        $this->assertNotNull($this->orderRow($test, $order));
        $this->assertSame(1, $this->buyers($test));
    }

    /**
     * R19-Q7: an order cancelled while the results were locked stayed a purchase in them for good, and counted twice
     * when it was put back.
     */
    public function testAnOrderCancelledWhileTheResultsAreLockedIsPutRightOnItsNextSave(): void
    {
        $cancelled = $this->createStatus();
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];
        foreach (['{{%abtestcraft_daily_stats}}', '{{%abtestcraft_segment_stats}}', '{{%abtestcraft_visitor_goals}}'] as $locked) {
            $this->visitorId = StringHelper::UUID();
            $test = $this->createTest();
            $this->assign($test);
            $order = $this->createCart(30.0);
            $this->complete($order);
            $this->assertSame([1, 1], [$this->buyers($test), $this->segmentBuyers($test)]);

            $other = $this->holdLock($locked, $test);
            try {
                $this->changeStatus($order, $cancelled);
            } finally {
                $other->rollBack();
            }
            $this->assertFalse((bool) $this->orderRow($test, $order)['excluded'], "$locked: all of it or nothing");
            $this->assertSame([1, 1, 1], [$this->buyers($test), $this->segmentBuyers($test), $this->events($test)], $locked);

            $fresh = Commerce::getInstance()->getOrders()->getOrderById((int) $order->id);
            $this->assertTrue(Craft::$app->getElements()->saveElement($fresh, false));
            $this->assertTrue((bool) $this->orderRow($test, $order)['excluded'], $locked);
            $this->assertSame([0, 0, 0], [$this->buyers($test), $this->segmentBuyers($test), $this->events($test)], $locked);
            $this->assertFalse((bool) VisitorRecord::findOne(['testId' => $test->id])->converted, $locked);

            $fresh->orderStatusId = null;
            $this->assertTrue(Craft::$app->getElements()->saveElement($fresh, false));
            $this->assertSame([1, 1, 1], [$this->buyers($test), $this->segmentBuyers($test), $this->events($test)], "$locked: once");
        }
    }

    /**
     * R19-Q9: the connection was lost after an order was marked as its buyer's purchase and before that was counted.
     */
    public function testAPurchaseMarkedButNeverCountedIsCountedOnTheOrdersNextSave(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $tracking = $plugin->tracking;
        $plugin->set('tracking', new class extends TrackingService {
            public function recordVisitorConversion(
                Test $test,
                VisitorRecord $visitorRecord,
                string $conversionType,
                ?int $goalId = null,
                ?DateTime $date = null,
                bool $checkLater = false,
            ): bool {
                throw new \RuntimeException('R19 test: the connection is gone');
            }
        });
        try {
            $this->complete($order);
        } finally {
            $plugin->set('tracking', $tracking);
        }
        $this->assertTrue((bool) $this->orderRow($test, $order)['countsAsPurchase']);
        $this->assertSame(0, $this->buyers($test));

        foreach (['counted', 'and once'] as $which) {
            $fresh = Commerce::getInstance()->getOrders()->getOrderById((int) $order->id);
            $this->assertTrue(Craft::$app->getElements()->saveElement($fresh, false));
            $this->assertSame([1, 1], [$this->buyers($test), $this->segmentBuyers($test)], $which);
        }
    }

    /**
     * Another connection holds the test's rows in one of the plugin's tables (on Postgres, the whole table)
     */
    private function holdLock(string $table, Test $test): \PDO
    {
        $db = Craft::$app->getDb();
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $name = $db->quoteTableName($db->getSchema()->getRawTableName($table));
        $other->beginTransaction();
        if ($db->getIsPgsql()) {
            $other->exec("LOCK TABLE $name IN EXCLUSIVE MODE");
        } else {
            $other->query("SELECT * FROM $name WHERE testId = " . (int) $test->id . ' FOR UPDATE')->fetchAll();
        }

        return $other;
    }

    private function inAQueueJob(callable $work): void
    {
        $queue = Craft::$app->getQueue();
        $event = new \yii\queue\ExecEvent(['id' => 'r18', 'ttr' => 300, 'attempt' => 1]);
        $queue->trigger(\yii\queue\Queue::EVENT_BEFORE_EXEC, $event);
        try {
            $work();
        } finally {
            $queue->trigger(\yii\queue\Queue::EVENT_AFTER_EXEC, $event);
        }
    }

    /**
     * A cart saved without any visitor's cookie, so it's linked to nobody
     */
    private function createOrderWithoutAVisitor(bool $withItem = true): Order
    {
        $cookie = $_COOKIE['_abtestcraft_vid'] ?? null;
        unset($_COOKIE['_abtestcraft_vid']);
        if ($withItem) {
            $order = $this->createCart(30.0);
        } else {
            $order = new Order();
            $order->number = Commerce::getInstance()->getCarts()->generateCartNumber();
            $order->storeId = Commerce::getInstance()->getStores()->getPrimaryStore()->id;
            $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
            $this->orders[] = $order;
        }
        if ($cookie !== null) {
            $_COOKIE['_abtestcraft_vid'] = $cookie;
        }

        return $order;
    }

    public function testCompletingAnOrderStaysFast(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        // One order first, so the timing is the plugin's work and not loading classes and table schemas
        // (a live site has those warm; a cold first call here ranged from 50 to 180 ms)
        $warmUp = $this->createCart(10.0);
        $warmUp->isCompleted = true;
        $warmUp->dateOrdered = new DateTime();
        $this->commerce->recordOrder($warmUp);

        $order = $this->createCart(30.0);
        $order->isCompleted = true;
        $order->dateOrdered = new DateTime();

        $start = microtime(true);
        $this->commerce->recordOrder($order);
        $ms = (microtime(true) - $start) * 1000;

        $this->assertNotNull($this->orderRow($test, $order));
        // Warm, it takes about 3-8 ms locally: the margin is for slower CI runners
        $this->assertLessThan(50, $ms, sprintf('Recording an order took %.1f ms', $ms));
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * A running test with one variant and a Purchases goal, on the primary site
     */
    // ========================================
    // The form's estimate and the settings (step 3)
    // ========================================

    public function testBuyerSpendForTheEstimateIsCappedLikeTheResults(): void
    {
        [$storeId, $siteId] = $this->secondStore();
        $cancelled = $this->createStatus($storeId);
        ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses = [$cancelled->uid];

        // 29 orders: too few to measure the store's spend
        for ($i = 0; $i < 29; $i++) {
            $this->complete($this->createCart(20.0, $storeId));
        }
        // An excluded order doesn't count either
        $excluded = $this->createCart(500.0, $storeId);
        $this->complete($excluded);
        $excluded->orderStatusId = $cancelled->id;
        $this->assertTrue(Craft::$app->getElements()->saveElement($excluded, false));

        $spend = $this->commerce->getBuyerSpend($siteId);
        $this->assertSame(29, $spend['orders']);
        $this->assertSame('EUR', $spend['currency']);
        $this->assertNull($spend['mean']);
        $this->assertNull($spend['sd']);

        // The 30th order, a very large one: capped at the 99th percentile of buyers,
        // 20 + 0.71 × (1000 − 20) = 715.80 (orders without a customer are a buyer each)
        $this->complete($this->createCart(1000.0, $storeId));
        $spend = $this->commerce->getBuyerSpend($siteId);
        $this->assertSame(30, $spend['orders']);
        $this->assertSame(30, $spend['buyers']);
        $mean = (29 * 20 + 715.8) / 30;
        $this->assertEqualsWithDelta($mean, $spend['mean'], 0.01);
        $variance = (29 * (20 - $mean) ** 2 + (715.8 - $mean) ** 2) / 29;
        $this->assertEqualsWithDelta(sqrt($variance), $spend['sd'], 0.01);

        // A site without a store
        $this->assertNull($this->commerce->getBuyerSpend(999999));
    }

    public function testSettingsStoresAndStatuses(): void
    {
        [$storeId] = $this->secondStore();
        $stores = $this->commerce->getStoresForSettings();
        $this->assertGreaterThanOrEqual(2, count($stores));
        $currencies = array_column($stores, 'currency');
        $this->assertContains('EUR', $currencies);
        foreach ($stores as $store) {
            $this->assertNotEmpty($store['statuses']);
            $this->assertMatchesRegularExpression('/^[0-9a-f\-]{36}$/i', $store['statuses'][0]['uid']);
        }
    }

    public function testNoStatusTickedSavesAnEmptyList(): void
    {
        // The settings form posts an empty string when no status is ticked
        $settings = new Settings();
        $settings->setAttributes(['excludedOrderStatuses' => ''], false);
        $this->assertSame([], $settings->excludedOrderStatuses);

        $uid = StringHelper::UUID();
        $settings->setAttributes(['excludedOrderStatuses' => ['', $uid]], false);
        $this->assertSame([$uid], $settings->excludedOrderStatuses);
        $this->assertTrue($settings->validate(['excludedOrderStatuses']));

        $settings->setAttributes(['excludedOrderStatuses' => ['not-a-uid']], false);
        $this->assertFalse($settings->validate(['excludedOrderStatuses']));
    }

    public function testHistoryNamesWhatPurchasesIsJudgedOn(): void
    {
        $test = $this->createTest();
        $activity = ABTestCraft::getInstance()->activity;
        $before = $activity->describeSettings($test);
        $this->assertSame('Revenue per visitor', $before['judgeOn']['value']);

        $goal = $test->getEnabledGoals()[0];
        $config = Json::encode(['judgeOn' => Goal::JUDGE_RATE]);
        Db::update('{{%abtestcraft_goals}}', ['config' => $config], ['id' => $goal->id]);
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $after = $activity->describeSettings($test);
        $this->assertSame('Purchase rate', $after['judgeOn']['value']);
        // Its own line only: the goal settings line doesn't change with it
        $this->assertSame($before['goalSettings']['value'], $after['goalSettings']['value']);

        // Without a Purchases goal there's nothing to say
        $phoneOnly = $this->createTest(['goals' => [Goal::TYPE_PHONE]]);
        $this->assertSame('', $activity->describeSettings($phoneOnly)['judgeOn']['value']);
    }

    /**
     * R17-R1: "Don't count orders with these statuses" set in config/abtestcraft.php is what the site runs with,
     * but changing it there didn't recheck orders already in tests (the recheck only listened to project config)
     */
    public function testAnExcludedStatusChangedInTheConfigFileRechecksOrders(): void
    {
        $cancelled = $this->createStatus();
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $this->changeStatus($order, $cancelled);
        $settings = ABTestCraft::getInstance()->getSettings();
        $settings->excludedOrderStatuses = [];
        // Checked against the list the site ran with (the first check records it, and queues nothing)
        Db::delete('{{%abtestcraft_state}}', ['key' => self::RECHECK_STATE]);
        $this->commerce->queueExcludedStatusesRecheck();
        $this->runQueuedRecheck(0);
        $this->assertSame(1, $this->buyers($test));

        // The file now ticks Cancelled: the once-a-minute check notices, once
        $settings->excludedOrderStatuses = [$cancelled->uid];
        ABTestCraft::getInstance()->rules->tick();
        $this->commerce->queueExcludedStatusesRecheck();
        $this->runQueuedRecheck();
        $this->assertTrue((bool) $this->orderRow($test, $order)['excluded'], 'Ticked in the file: it stops counting');
        $this->assertSame(0, $this->buyers($test));
        $this->commerce->queueExcludedStatusesRecheck();
        $this->runQueuedRecheck(0);

        // And removed from it again
        $settings->excludedOrderStatuses = [];
        $this->commerce->queueExcludedStatusesRecheck();
        $this->runQueuedRecheck();
        $this->assertFalse((bool) $this->orderRow($test, $order)['excluded'], 'Unticked in the file: it counts again');
        $this->assertSame(1, $this->buyers($test));
    }

    /**
     * R17-R4: the recheck ran inside the settings save, once for each project config path the save reported
     * (three), so a store with thousands of orders in a changed status waited on it, three times
     */
    public function testChangingTheExcludedStatusesQueuesOneRecheck(): void
    {
        $cancelled = $this->createStatus();
        $plugin = ABTestCraft::getInstance();
        $plugins = Craft::$app->getPlugins();
        $original = $plugin->getSettings()->excludedOrderStatuses;
        try {
            $this->assertTrue($plugins->savePluginSettings($plugin, ['excludedOrderStatuses' => [$cancelled->uid]]));
            $this->runQueuedRecheck(1);
            $this->assertSame(
                json_encode([$cancelled->uid]),
                $plugin->state->get('excludedStatusesChecked'),
                'Orders are checked against the new list'
            );
        } finally {
            $plugins->savePluginSettings($plugin, ['excludedOrderStatuses' => $original]);
        }
    }

    /**
     * R17-R2: an order counted in one of its visitor's tests but not another (a lock on the other's row) kept its
     * cart link, but its next save only counted orders that no test had, so the second test never counted it
     */
    public function testAnOrderThatFailedInOneOfTwoTestsIsCountedOnItsNextSave(): void
    {
        $first = $this->createTest();
        $second = $this->createTest();
        $this->assign($first);
        $this->assign($second);
        $order = $this->createCart(30.0);

        $other = $this->holdOrdersLock($second, $order, true);
        try {
            $this->complete($order);
        } finally {
            $other->rollBack();
        }
        $this->assertSame(1, $this->buyers($first));
        $this->assertSame(0, $this->buyers($second), 'Not counted under the lock');

        unset($_COOKIE['_abtestcraft_vid']); // a later save: the control panel, a webhook
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->assertSame(1, $this->buyers($first), 'Counted once in the first test');
        $this->assertSame(1, $this->buyers($second), "Counted in the second test on the order's next save");
        $this->assertFalse($this->cartLinked($order));
    }

    /**
     * R20-JK-1: on several servers, whose clocks differ a little, an order placed right after joining the test looked
     * older than its visitor and wasn't counted
     */
    public function testAnOrderRightAfterJoiningCountsWhenClocksDiffer(): void
    {
        $test = $this->createTest();
        $visitor = $this->assign($test);
        $orders = fn(): int => (int) (new Query())->from('{{%abtestcraft_orders}}')->where(['testId' => $test->id])->count();
        foreach (['+60 seconds' => 0, '+8 seconds' => 1] as $joined => $expected) {
            Db::update('{{%abtestcraft_visitors}}', ['dateCreated' => Db::prepareDateForDb(new DateTime($joined))], ['id' => $visitor->id]);
            $this->complete($this->createCart(30.0));
            $this->assertSame($expected, $orders(), $joined);
        }
    }

    /**
     * R17-R3: a purchase counted on the order's next save (its counting at completion failed) was counted on the
     * day of that save, not the day the order was placed
     */
    public function testALateCountedOrderCountsOnTheDayItWasPlaced(): void
    {
        $test = $this->createTest();
        $visitor = $this->assign($test);
        Db::update('{{%abtestcraft_visitors}}', ['dateCreated' => Db::prepareDateForDb(new DateTime('-5 days'))], ['id' => $visitor->id]);
        $order = $this->createCart(30.0);
        $other = $this->holdOrdersLock($test, $order);
        try {
            $this->complete($order);
        } finally {
            $other->rollBack();
        }
        // Placed three days ago; its next save (a status change in the control panel, say) is today
        Db::update('{{%commerce_orders}}', ['dateOrdered' => Db::prepareDateForDb(new DateTime('-3 days'))], ['id' => $order->id]);
        $order = Order::find()->id($order->id)->status(null)->one();
        unset($_COOKIE['_abtestcraft_vid']);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));

        $this->assertSame(1, $this->buyers($test));
        $row = $this->orderRow($test, $order);
        $days = (new Query())->select(['date'])->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => Goal::TYPE_PURCHASE])
            ->andWhere(['>', 'convertedVisitors', 0])
            ->column();
        $placed = \livehand\abtestcraft\helpers\SiteTime::date(new DateTime($row['dateOrdered'], new \DateTimeZone('UTC')));
        $this->assertSame([$placed], array_map(fn($d) => substr((string) $d, 0, 10), $days), 'Counted on the day it was placed');
    }

    /** The recheck the settings change queued ran ($expected jobs were queued) */
    private function runQueuedRecheck(int $expected = 1): void
    {
        $queued = (int) (new Query())->from('{{%queue}}')->where(['description' => self::RECHECK_JOB])->count();
        $this->assertSame($expected, $queued, "$expected recheck(s) queued");
        Db::delete('{{%queue}}', ['description' => self::RECHECK_JOB]);
        if ($expected > 0) {
            (new RecheckExcludedStatusesJob())->execute(Craft::$app->getQueue());
        }
    }

    /**
     * Another connection holds a lock the plugin's insert of the order row waits on: the whole table on Postgres
     * (as a migration would), or only the test's row ($rowOnly, and always on MySQL)
     */
    private function holdOrdersLock(Test $test, Order $order, bool $rowOnly = false): \PDO
    {
        $db = Craft::$app->getDb();
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $table = $db->quoteTableName($db->getSchema()->getRawTableName(CommerceService::ORDERS_TABLE));
        $other->beginTransaction();
        if ($db->getIsPgsql() && !$rowOnly) {
            // As a migration's ALTER TABLE, a VACUUM FULL or a LOCK TABLE would
            $other->exec("LOCK TABLE $table IN ACCESS EXCLUSIVE MODE");
        } else {
            // A row lock on the same unique key (MySQL's LOCK TABLES would also lock Commerce's own tables)
            $now = Db::prepareDateForDb(new DateTime());
            $columns = implode(', ', array_map(fn($c) => $db->quoteColumnName($c), ['testId', 'orderId', 'visitorId', 'variant',
                'currency', 'dateOrdered', 'amountNet', 'amountTotal', 'excluded', 'countsAsPurchase', 'dateCreated', 'dateUpdated', 'uid']));
            $other->exec("INSERT INTO $table ($columns) VALUES (" . (int) $test->id . ', ' . (int) $order->id
                . ", 'other', 'control', 'USD', '$now', 0, 0, false, false, '$now', '$now', '" . StringHelper::UUID() . "')");
        }
        return $other;
    }

    /**
     * R16-L1: an order completed while the plugin's orders table was locked lost its cart link before counting
     * failed, and Commerce completes an order outside a transaction, so nothing undid it: the purchase was never
     * counted, although the README says the order's next save counts it.
     */
    public function testAnOrderCompletedWhileTheOrdersTableIsLockedIsCountedOnItsNextSave(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        $other = $this->holdOrdersLock($test, $order);
        try {
            $this->complete($order);
        } finally {
            $other->rollBack();
        }

        // README: "a purchase that couldn't be counted is counted on the order's next save". (Without validating:
        // that would give this order, paid with no gateway, the site's default one, Dummy here)
        unset($_COOKIE['_abtestcraft_vid']); // a later save: the control panel, a webhook
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->assertSame(1, $this->buyers($test), 'Counted on the order\'s next save');
    }

    /**
     * R16-L1: with the conversions table locked, the order was marked as the buyer's purchase and the failure came
     * before the mark was taken back: the order said buyer, Purchases didn't count it, and its next save skipped it.
     */
    public function testAnOrderCompletedWhileConversionsAreLockedIsCountedOnItsNextSave(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);

        $db = Craft::$app->getDb();
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $table = $db->quoteTableName($db->getSchema()->getRawTableName('{{%abtestcraft_visitor_goals}}'));
        if ($db->getIsPgsql()) {
            $other->beginTransaction();
            $other->exec("LOCK TABLE $table IN ACCESS EXCLUSIVE MODE");
        } else {
            // A row lock on the same unique key (LOCK TABLES would reach Craft's elements table through the foreign keys)
            $other->beginTransaction();
            $now = Db::prepareDateForDb(new DateTime());
            $other->exec("INSERT INTO $table (testId, visitorId, goalType, dateCreated, dateUpdated, uid) VALUES ("
                . (int) $test->id . ", '{$this->visitorId}', '" . Goal::TYPE_PURCHASE . "', '$now', '$now', '" . StringHelper::UUID() . "')");
        }
        try {
            $this->complete($order);
        } finally {
            $other->rollBack();
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($order));
        $row = $this->orderRow($test, $order);
        $this->assertSame((bool) ($row['countsAsPurchase'] ?? false), $this->buyers($test) === 1,
            'The order row says buyer exactly when the results count the purchase');
        $this->assertSame(1, $this->buyers($test), 'Counted on the order\'s next save');
    }

    /**
     * R16-J2: a refund made while the order's row was locked (a long report, say) wasn't counted, and the order's
     * next save only looked at the order's value, so it never was.
     */
    public function testARefundMadeWhileTheOrdersRowIsLockedIsCountedOnItsNextSave(): void
    {
        $test = $this->createTest();
        $this->assign($test);
        $order = $this->createCart(30.0);
        $this->complete($order);
        $this->assertNotNull($this->orderRow($test, $order));

        $db = Craft::$app->getDb();
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $table = $db->quoteTableName($db->getSchema()->getRawTableName(CommerceService::ORDERS_TABLE));
        $other->beginTransaction();
        if ($db->getIsPgsql()) {
            $other->exec("LOCK TABLE $table IN ACCESS EXCLUSIVE MODE");
        } else {
            $other->query("SELECT * FROM $table WHERE " . $db->quoteColumnName('orderId') . ' = ' . (int) $order->id . ' FOR UPDATE')->fetchAll();
        }
        try {
            $this->refund($order, 10.0);
        } finally {
            $other->rollBack();
        }
        $this->assertEquals(0, (float) $this->orderRow($test, $order)['refundedTotal'], 'Not counted under the lock');

        unset($_COOKIE['_abtestcraft_vid']);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order));
        $this->assertEquals(10, (float) $this->orderRow($test, $order)['refundedTotal'], "Counted on the order's next save");
    }

    private function createTest(array $attributes = []): Test
    {
        [$entryId, $variantId] = array_map('intval', (new Query())
            ->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->limit(2)->column());

        $record = new TestRecord();
        $record->siteId = $attributes['siteId'] ?? Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Commerce test';
        $record->handle = 'commerce' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $entryId;
        $record->goalType = Goal::TYPE_PHONE; // legacy column; the form always posts one of the old types
        $record->goalScope = Test::GOAL_SCOPE_ANY;
        $record->startedAt = Db::prepareDateForDb(new DateTime('-1 day'));
        $record->save(false);
        $this->testIds[] = (int) $record->id;

        $now = Db::prepareDateForDb(new DateTime());
        Db::insert('{{%abtestcraft_variants}}', [
            'testId' => $record->id, 'key' => 'variant', 'sortOrder' => 0, 'entryId' => $variantId,
            'trafficShare' => 50, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
        ]);

        foreach ($attributes['goals'] ?? [Goal::TYPE_PURCHASE] as $i => $type) {
            (new GoalRecord([
                'testId' => $record->id,
                'goalType' => $type,
                'isEnabled' => true,
                'config' => $type === Goal::TYPE_PURCHASE ? ['judgeOn' => Goal::JUDGE_REVENUE] : [],
                'sortOrder' => $i,
            ]))->save(false);
        }

        return ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
    }

    private function assign(Test $test, string $variant = 'variant'): VisitorRecord
    {
        $_COOKIE['_abtestcraft_vid'] = $this->visitorId;

        $visitor = new VisitorRecord();
        $visitor->testId = (int) $test->id;
        $visitor->visitorId = $this->visitorId;
        $visitor->variant = $variant;
        $visitor->converted = false;
        $visitor->device = 'desktop';
        $visitor->visitorType = 'new';
        $visitor->utmCampaign = '(none)';
        $visitor->utmSource = '(none)';
        $visitor->save(false);

        return $visitor;
    }

    /**
     * A saved cart with one custom line item (no products needed)
     */
    private function createCart(float $price, ?int $storeId = null): Order
    {
        $order = new Order();
        $order->number = Commerce::getInstance()->getCarts()->generateCartNumber();
        $order->storeId = $storeId ?? Commerce::getInstance()->getStores()->getPrimaryStore()->id;
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->orders[] = $order;

        $this->addItem($order, $price, 'ABTC-TEST');

        return $order;
    }

    private function addItem(Order $order, float $price, string $sku): void
    {
        $lineItem = Commerce::getInstance()->getLineItems()->create($order, [
            'sku' => $sku . '-' . StringHelper::randomString(4),
            'description' => 'ABTestCraft test item',
            'price' => $price,
            'qty' => 1,
            'taxCategoryId' => Commerce::getInstance()->getTaxCategories()->getDefaultTaxCategory()->id,
            'shippingCategoryId' => Commerce::getInstance()->getShippingCategories()
                ->getDefaultShippingCategory((int) $order->storeId)->id,
        ], LineItemType::Custom);
        $order->addLineItem($lineItem);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
    }

    private function complete(Order $order): void
    {
        $this->assertTrue($order->markAsComplete());
    }

    private function adjustment(string $type, float $amount): OrderAdjustment
    {
        $adjustment = new OrderAdjustment();
        $adjustment->type = $type;
        $adjustment->name = $type;
        $adjustment->amount = $amount;

        return $adjustment;
    }

    /**
     * A refund transaction, saved as Commerce saves it (which fires its save
     * event, so the plugin records it then)
     */
    private function refund(
        Order $order,
        float $amount,
        string $status = 'success',
        ?float $paymentAmount = null,
        ?string $paymentCurrency = null,
    ): Transaction {
        $transaction = new Transaction();
        $transaction->orderId = (int) $order->id;
        $transaction->type = 'refund';
        $transaction->status = $status;
        $transaction->amount = $amount;
        $transaction->paymentAmount = $paymentAmount ?? $amount;
        $transaction->currency = $order->currency;
        $transaction->paymentCurrency = $paymentCurrency ?? $order->currency;
        $transaction->paymentRate = $paymentAmount !== null ? $paymentAmount / $amount : 1;
        $this->assertTrue(
            Commerce::getInstance()->getTransactions()->saveTransaction($transaction),
            json_encode($transaction->getErrors())
        );

        return $transaction;
    }

    /**
     * A successful payment of the order, as a gateway saves it
     */
    private function pay(Order $order, float $amount): void
    {
        $transaction = new Transaction();
        $transaction->orderId = (int) $order->id;
        $transaction->type = 'purchase';
        $transaction->status = 'success';
        $transaction->amount = $amount;
        $transaction->paymentAmount = $amount;
        $transaction->currency = $order->currency;
        $transaction->paymentCurrency = $order->currency;
        $transaction->paymentRate = 1;
        $this->assertTrue(
            Commerce::getInstance()->getTransactions()->saveTransaction($transaction),
            json_encode($transaction->getErrors())
        );
    }

    private function createStatus(?int $storeId = null): OrderStatus
    {
        $status = new OrderStatus();
        $status->storeId = $storeId ?? Commerce::getInstance()->getStores()->getPrimaryStore()->id;
        $status->name = 'ABTestCraft cancelled';
        $status->handle = 'abtcCancelled' . StringHelper::randomString(6);
        $status->color = 'red';
        $this->assertTrue(Commerce::getInstance()->getOrderStatuses()->saveOrderStatus($status));
        $this->statusIds[] = (int) $status->id;

        return $status;
    }

    /**
     * Commerce records a status change (and fires its event) only for orders
     * with a customer; these test orders have none, so fire it here
     */
    private function changeStatus(Order $order, OrderStatus $status): void
    {
        $order->orderStatusId = $status->id;
        $this->assertTrue(Craft::$app->getElements()->saveElement($order, false));
        Commerce::getInstance()->getOrderHistories()->trigger(
            OrderHistories::EVENT_ORDER_STATUS_CHANGE,
            new OrderStatusEvent(['orderHistory' => new OrderHistory(), 'order' => $order])
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function orderRow(Test $test, Order $order): ?array
    {
        $row = (new Query())->from(CommerceService::ORDERS_TABLE)
            ->where(['testId' => $test->id, 'orderId' => $order->id])->one();

        return $row ?: null;
    }

    private function buyers(Test $test, string $goalType = Goal::TYPE_PURCHASE): int
    {
        return (int) (new Query())->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => $goalType === TrackingService::ANY_GOAL ? null : $goalType])
            ->sum('[[convertedVisitors]]');
    }

    /**
     * The raw "all events" total for Purchases
     */
    private function events(Test $test): int
    {
        return (int) (new Query())->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => Goal::TYPE_PURCHASE])
            ->sum('[[conversions]]');
    }

    private function segmentBuyers(Test $test): int
    {
        return (int) (new Query())->from('{{%abtestcraft_segment_stats}}')
            ->where(['testId' => $test->id, 'goalType' => Goal::TYPE_PURCHASE, 'dimension' => 'device'])
            ->sum('[[convertedVisitors]]');
    }

    private function cartLinked(Order $order): bool
    {
        return (new Query())->from(CommerceService::CARTS_TABLE)->where(['orderId' => $order->id])->exists();
    }

    /**
     * A store other than the primary one, and a site it serves
     *
     * @return array{int, int} store ID, site ID
     */
    private function secondStore(): array
    {
        $primaryId = (int) Commerce::getInstance()->getStores()->getPrimaryStore()->id;
        foreach (Commerce::getInstance()->getStores()->getAllSiteStores() as $siteStore) {
            if ((int) $siteStore->storeId !== $primaryId) {
                return [(int) $siteStore->storeId, (int) $siteStore->siteId];
            }
        }
        $this->fail('Needs a second store serving a site of its own (see tests/ci/setup-site.sh)');
    }
}
