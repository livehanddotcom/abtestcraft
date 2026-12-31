<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\commerce\elements\Order;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\helpers\Statistics;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\jobs\RecheckExcludedStatusesJob;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\VisitorRecord;
use yii\base\Event;
use yii\db\Expression;
use yii\db\IntegrityException;

/**
 * Craft Commerce goals: Purchases (with each order's value) and Added to cart.
 *
 * How an order is linked to a test visitor:
 *
 * 1. While the visitor shops, each save of their cart stores "cart → visitor"
 *    (site requests with the visitor's cookie only). The cart's ID is the
 *    order's ID.
 * 2. When the order completes, in any request (the visitor's own, or a payment
 *    provider's webhook without their cookies), the visitor comes from that
 *    link, or from the cookie. The order counts in every running test with a
 *    Purchases goal, on a site of the order's store, that the visitor is in.
 * 3. Edits (in the control panel), refunds and status changes adjust the
 *    order while its test runs.
 *
 * Commerce is optional: its events are only listened to when it's installed,
 * and nothing here runs otherwise. A failure here is logged and never reaches
 * the order: checkout must not break or slow down.
 */
class CommerceService extends Component
{
    public const ORDERS_TABLE = '{{%abtestcraft_orders}}';
    public const CARTS_TABLE = '{{%abtestcraft_carts}}';

    /** Cart links are kept this long without changes (Commerce's own cart expiry by default) */
    public const CART_LINK_DAYS = 90;

    /** Seconds an order can be older than its visitor's record and still count */
    private const CLOCK_DIFFERENCE = 10;

    /** The excluded statuses orders in tests were last checked against (JSON list of UIDs) */
    public const CHECKED_STATUSES_KEY = 'excludedStatusesChecked';

    /** When the recheck was last queued (a timestamp; empty once it ran) */
    private const RECHECK_QUEUED_KEY = 'excludedStatusesRecheckQueued';

    /** The new-test form's estimate reads this many days of the store's orders... */
    public const ESTIMATE_DAYS = 90;

    /** ...and uses their spend once there are at least this many (otherwise it asks for the average order) */
    public const ESTIMATE_MIN_ORDERS = 30;

    // Referenced by name, so the events are only registered when Commerce exists
    private const ORDER = 'craft\commerce\elements\Order';
    private const PAYMENTS = 'craft\commerce\services\Payments';
    private const ORDER_HISTORIES = 'craft\commerce\services\OrderHistories';
    private const TRANSACTIONS = 'craft\commerce\services\Transactions';
    private const DUMMY_GATEWAY = 'craft\commerce\gateways\Dummy';

    /** @var array<int, string> Cart links already checked in this request: order ID => visitor ID */
    private array $linked = [];

    /** @var array<int, true> Orders completing in this request (their completion's own save comes first) */
    private array $completing = [];

    /**
     * @var array<int, object[]> Carts (by object) with something added since they were last saved: the line items
     */
    private array $pendingAdds = [];

    /**
     * Whether Craft Commerce is installed and enabled
     */
    public function isCommerceInstalled(): bool
    {
        return class_exists(self::ORDER) && Craft::$app->getPlugins()->isPluginEnabled('commerce');
    }

    /**
     * Why Commerce's goals aren't being counted, to start a sentence: it's
     * installed but switched off, or it isn't installed (or its files are gone)
     */
    public function missingReason(): string
    {
        return $this->isSwitchedOff() ? 'Craft Commerce is switched off' : "Craft Commerce isn't installed";
    }

    /**
     * Installed, with its files, but switched off in Settings → Plugins
     */
    protected function isSwitchedOff(): bool
    {
        return class_exists(self::ORDER)
            && Craft::$app->getPlugins()->isPluginInstalled('commerce')
            && !Craft::$app->getPlugins()->isPluginEnabled('commerce');
    }

    /**
     * Whether a test is judged on purchases that can't be counted (Commerce is gone): more visitors won't give it a
     * result, so there's no time to estimate
     */
    public function cantReachResult(Test $test): bool
    {
        return $test->primaryGoalType === Goal::TYPE_PURCHASE
            && $this->testsMissingCommerce([(int) $test->id]) !== [];
    }

    /**
     * Of these tests, the ones with a Purchases or Added to cart goal switched
     * on while Commerce isn't installed, so those goals aren't being counted.
     * One query, and none at all with Commerce installed (Tests list, weekly summary).
     *
     * @param int[] $testIds
     * @return int[]
     */
    public function testsMissingCommerce(array $testIds): array
    {
        if ($testIds === [] || $this->isCommerceInstalled()) {
            return [];
        }

        return array_map('intval', GoalRecord::find()
            ->select('testId')
            ->distinct()
            ->where(['testId' => $testIds, 'isEnabled' => true, 'goalType' => Goal::SERVER_SIDE_TYPES])
            ->column());
    }

    /**
     * Whether this is the request of a visitor who has been in a test: their cookie says so. For anyone else there's
     * nothing to note about a cart, so the database isn't asked (updating a cart saves it, and adds every line again).
     */
    private function isTestVisitor(): bool
    {
        return VisitorRequest::isOwn() && ABTestCraft::getInstance()->assignment->getVisitorId() !== null;
    }

    /**
     * Listen for Commerce's events (when Commerce exists)
     */
    public function registerEventHandlers(): void
    {
        if (!class_exists(self::ORDER)) {
            return;
        }

        Event::on(self::ORDER, 'afterSave', function (Event $event) {
            $order = $event->sender;
            if (!$order instanceof Order) {
                return;
            }
            if ($order->isCompleted) {
                // The save of its completion: counted once it's completed. Only that save, so an order whose
                // completion another plugin broke off is counted on its next one (R18-O7)
                if (isset($this->completing[(int) $order->id])) {
                    unset($this->completing[(int) $order->id]);

                    return;
                }
                $this->guardCount((int) $order->id, 'Recording an order edit', $this->recordOrderEdit(...));
            } elseif ($this->isTestVisitor()) {
                $this->guard($order->id, 'Linking a cart', fn() => $this->linkCart($order));
            }
        });

        // Its completion saves it first: counted at the end of completing, not in that save
        Event::on(self::ORDER, Order::EVENT_BEFORE_COMPLETE_ORDER, function (Event $event) {
            if ($event->sender instanceof Order && $event->sender->id) {
                $this->completing[(int) $event->sender->id] = true;
            }
        });
        Event::on(self::ORDER, Order::EVENT_AFTER_COMPLETE_ORDER, function (Event $event) {
            $order = $event->sender;
            if ($order instanceof Order) {
                unset($this->completing[(int) $order->id]);
                $this->guardCount((int) $order->id, 'Recording an order', function (Order $current) {
                    // Not if completing it was undone (R18-O2)
                    if ($current->isCompleted) {
                        $this->recordOrder($current);
                    }
                });
            }
        });

        // Commerce's "update cart" puts every line item back in the cart with
        // the same event as an add, so only a new item or a higher quantity
        // is one; counted once the cart is saved (an add Commerce refuses,
        // out of stock say, never is)
        Event::on(self::ORDER, Order::EVENT_AFTER_ADD_LINE_ITEM, function (Event $event) {
            $order = $event->sender;
            if ($order instanceof Order && $this->isTestVisitor()) {
                $this->guard($order->id, 'Recording an add to cart', function () use ($order, $event) {
                    if ($this->isAnAdd($event)) {
                        $this->pendingAdds[spl_object_id($order)][] = $event->lineItem ?? null;
                    }
                });
            }
        });

        Event::on(self::ORDER, 'afterSave', function (Event $event) {
            $order = $event->sender;
            if ($order instanceof Order && isset($this->pendingAdds[spl_object_id($order)])) {
                $added = array_filter($this->pendingAdds[spl_object_id($order)]);
                unset($this->pendingAdds[spl_object_id($order)]);
                $this->guard($order->id, 'Recording an add to cart', function () use ($order, $added) {
                    if ($this->areInTheCart($order, $added)) {
                        $this->recordAddToCart($order);
                    }
                }, true);
            }
        });

        Event::on(self::ORDER, 'afterDelete', function (Event $event) {
            $order = $event->sender;
            if ($order instanceof Order && $order->id) {
                $this->guard($order->id, 'Forgetting a deleted order', fn() => $this->forgetOrder((int) $order->id));
            }
        });

        Event::on(self::PAYMENTS, 'afterRefundTransaction', function (Event $event) {
            $refund = $event->refundTransaction ?? null;
            if ($refund instanceof Transaction) {
                $this->guard(
                    $refund->orderId,
                    'Recording a refund',
                    fn() => $this->oneAtATime((int) $refund->orderId, fn() => $this->recordRefund($refund)),
                    true,
                );
            }
        });

        // A refund that succeeds later (a gateway's webhook updates the transaction)
        Event::on(self::TRANSACTIONS, 'afterSaveTransaction', function (Event $event) {
            $transaction = $event->transaction ?? null;
            if ($transaction instanceof Transaction && $transaction->type === 'refund') {
                $this->guard(
                    $transaction->orderId,
                    'Recording a refund',
                    fn() => $this->oneAtATime((int) $transaction->orderId, fn() => $this->recordRefund($transaction)),
                    true,
                );
            }
        });
        Event::on(self::ORDER_HISTORIES, 'orderStatusChange', function (Event $event) {
            $order = $event->order ?? null;
            if ($order instanceof Order) {
                $this->guardCount(
                    (int) $order->id,
                    'Recording an order status change',
                    fn(Order $order) => $this->recordStatusChange($order),
                );
            }
        });

        // A cart link written in a transaction that was rolled back is gone: written again on the cart's next save
        // (R18-O7)
        Event::on(\craft\db\Connection::class, \craft\db\Connection::EVENT_ROLLBACK_TRANSACTION, function () {
            $this->linked = [];
            // So is a completion that was undone (a deadlock in Commerce's save of it, say): the next save counts it
            $this->completing = [];
        });
    }

    /**
     * Store which test visitor a cart belongs to: only in the visitor's own
     * site requests, only for visitors in a test (they have the visitor
     * cookie) who would be counted, and only when the link is new or changed.
     */
    public function linkCart(Order $order): void
    {
        if ($order->isCompleted || !$order->id) {
            return;
        }

        // Not the console, the control panel, or a queue job a visitor's browser happens to run (R18-O1)
        if (!VisitorRequest::isOwn()) {
            return;
        }

        $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        if ($visitorId === null) {
            return;
        }

        // Bots, control panel users and visitors without consent aren't linked
        if (ABTestCraft::getInstance()->visitorFilter->shouldExcludeRequest()) {
            // Consent withdrawn since a cart was linked: those links go too
            if (ABTestCraft::getInstance()->consent->hasWithdrawnConsent()) {
                $this->forgetVisitor($visitorId);
            } elseif (ABTestCraft::getInstance()->visitorFilter->isExcludedControlPanelUser()) {
                // An editor who logged in after their cart was linked: it's
                // theirs, wherever it's completed (a payment webhook, the
                // control panel), so it never counts (R13-D3)
                // Only their own link: staff open customers' carts too, to finish them (R19-JI-F2)
                Db::delete(self::CARTS_TABLE, ['orderId' => (int) $order->id, 'visitorId' => $visitorId]);
                unset($this->linked[(int) $order->id]);
            }
            return;
        }

        $orderId = (int) $order->id;
        if (($this->linked[$orderId] ?? null) === $visitorId) {
            return;
        }
        $this->linked[$orderId] = $visitorId;

        $existing = (new Query())
            ->select(['visitorId', 'dateUpdated'])
            ->from(self::CARTS_TABLE)
            ->where(['orderId' => $orderId])
            ->one();

        // Unchanged: refreshed once a day, so a cart still in use isn't cleaned up
        $dayAgo = (new DateTime())->modify('-1 day');
        if ($existing && $existing['visitorId'] === $visitorId) {
            $updated = DateTimeHelper::toDateTime($existing['dateUpdated']);
            if ($updated instanceof DateTime && $updated > $dayAgo) {
                return;
            }
        }

        // Only a visitor some running test would count this store's orders for
        // (the visitor cookie outlives tests). One assigned later is still
        // counted from their cookie when they pay.
        if ($this->getVisitorTests($visitorId, Goal::TYPE_PURCHASE, $order) === []) {
            return;
        }

        $now = Db::prepareDateForDb(new DateTime());
        Db::upsert(self::CARTS_TABLE, [
            'orderId' => $orderId,
            'visitorId' => $visitorId,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], [
            'visitorId' => $visitorId,
            'dateUpdated' => $now,
        ], [], false);
    }

    /**
     * Count a completed order in the running tests its visitor is in
     *
     * @return int The number of tests that counted it
     */
    public function recordOrder(Order $order): int
    {
        if (!$order->id) {
            return 0;
        }
        $orderId = (int) $order->id;
        $visitorId = $this->getCartVisitorId($orderId);
        $counted = $this->countOrder($order, $orderId, $visitorId);

        // Only once it's counted: if counting failed (the plugin's tables locked), the link stays, and the order's
        // next save counts it (recordOrderEdit). Commerce completes an order outside a transaction, so nothing undid
        // removing it first, and the purchase was lost (R16-L1)
        Db::delete(self::CARTS_TABLE, ['orderId' => $orderId]);
        unset($this->linked[$orderId]);

        return $counted;
    }

    /**
     * Count a completed order in each running test its visitor is in, unless already counted there
     */
    private function countOrder(Order $order, int $orderId, ?string $visitorId): int
    {
        // Orders paid with Commerce's Dummy gateway are always test purchases
        if ($this->isDummyGatewayOrder($order)) {
            return 0;
        }

        // Completed in the visitor's own request after they withdrew consent
        // (on a page that isn't a test's, so their cookies are still there).
        // A request without their cookie (a payment webhook) can't tell.
        $consent = ABTestCraft::getInstance()->consent;
        if (
            $visitorId !== null
            && VisitorRequest::isOwn()
            && !$consent->hasConsent()
            && ABTestCraft::getInstance()->assignment->getVisitorId() === $visitorId
        ) {
            // Not counted without consent; forgotten only if they said no (R13-C1)
            if ($consent->hasWithdrawnConsent()) {
                $this->forgetVisitor($visitorId);
            }
            return 0;
        }

        // Completed in the visitor's own request by someone "Exclude control panel users" leaves out: they
        // logged in after the cart was linked (an editor testing checkout)
        if (
            $visitorId !== null
            && VisitorRequest::isOwn()
            && ABTestCraft::getInstance()->visitorFilter->isExcludedControlPanelUser()
            && ABTestCraft::getInstance()->assignment->getVisitorId() === $visitorId
        ) {
            return 0;
        }

        // No link because it's counted already, for the visitor it was linked to: in the visitor's other tests too,
        // but never for someone else whose request this is (R18-O6)
        if ($visitorId === null) {
            $visitorId = $this->getOrderRows($orderId)[0]['visitorId'] ?? null;
        }

        // No cart link (for example a cart created before the visitor was in
        // a test): the visitor's own cookie, in their own request
        if ($visitorId === null) {
            if (
                !VisitorRequest::isOwn()
                || ABTestCraft::getInstance()->visitorFilter->shouldExcludeRequest()
            ) {
                return 0;
            }
            $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        }
        if ($visitorId === null) {
            return 0;
        }

        $dateOrdered = $order->dateOrdered ?? new DateTime();
        $excluded = null;
        $amounts = null;

        $counted = 0;
        foreach ($this->getVisitorTests($visitorId, Goal::TYPE_PURCHASE, $order) as [$test, $visitor, $goal]) {
            // Assigned after the order was placed: not this test's order. (A few seconds are allowed, as two servers'
            // clocks can differ by that: an order right after joining wasn't counted, R20-JK-1)
            $assigned = DateTimeHelper::toDateTime($visitor->dateCreated);
            if (
                $assigned instanceof DateTime
                && $assigned->getTimestamp() - $dateOrdered->getTimestamp() > self::CLOCK_DIFFERENCE
            ) {
                continue;
            }

            // Already counted (completion events can repeat): a cheap check first, so the common repeat doesn't
            // log a database error, or break a transaction it's inside on Postgres. The unique index still
            // catches two requests at the same moment
            $key = ['testId' => (int) $test->id, 'orderId' => $orderId];
            if ((new Query())->from(self::ORDERS_TABLE)->where($key)->exists()) {
                continue;
            }

            // Worked out once, and only for orders some test counts
            $excluded ??= $this->isExcludedStatus($order);
            $amounts ??= self::orderAmounts($order);

            $now = Db::prepareDateForDb(new DateTime());
            try {
                Craft::$app->getDb()->createCommand()->insert(self::ORDERS_TABLE, [
                    'testId' => (int) $test->id,
                    'orderId' => $orderId,
                    'visitorId' => $visitorId,
                    'variant' => (string) $visitor->variant,
                    'currency' => self::orderCurrency($order),
                    'dateOrdered' => Db::prepareDateForDb($dateOrdered),
                    'amountNet' => $amounts['net'],
                    'amountTotal' => $amounts['total'],
                    'excluded' => $excluded,
                    'countsAsPurchase' => false,
                    'device' => $visitor->device,
                    'visitorType' => $visitor->visitorType,
                    'utmCampaign' => $visitor->utmCampaign,
                    'utmSource' => $visitor->utmSource,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => StringHelper::UUID(),
                ])->execute();
            } catch (IntegrityException) {
                continue; // already counted (completion events can repeat)
            }

            if (!$excluded) {
                // On the day it was placed, also when it's counted later (R17-R3)
                $this->countAsPurchase($test, $visitor, $goal, $orderId, $dateOrdered);
            }
            $counted++;
        }

        return $counted;
    }

    /**
     * An order's refunds while its tests run: the refund transactions Commerce
     * has as successful, added up again from all of them each time, so a
     * refund is never counted twice (Commerce fires its refund event and
     * saves the transaction) and one that succeeds later (a gateway's
     * webhook updates it) still counts. A refund is of what was paid (tax and
     * shipping included), so "products after discounts" goes down by the same
     * share of the order. Never below zero.
     */
    public function recordRefund(Transaction $refund): void
    {
        if ($refund->type !== 'refund' || !$refund->orderId) {
            return;
        }
        $rows = $this->getOrderRows((int) $refund->orderId);
        if ($rows === []) {
            return;
        }

        [$refunded, $paid] = $this->refundedAmount((int) $refund->orderId, $refund);

        foreach ($rows as $row) {
            if ($this->getAdjustableTest((int) $row['testId'], (string) $row['variant']) === null) {
                continue;
            }
            $columns = self::refundedColumns((float) $row['amountNet'], (float) $row['amountTotal'], $refunded, $paid);
            $this->updateRow((int) $row['id'], $columns);
        }
    }

    /**
     * A counted order edited after it completed (line items, prices,
     * adjustments changed in the control panel): its value follows, while its
     * test runs, as refunds do. Its refunds stay what Commerce has, but never
     * more than the new value. Still a purchase at zero, like a full refund.
     *
     * Runs on every save of a completed order, so it costs three queries when the
     * order isn't counted (most orders) and writes only when the value or its
     * refunds changed. An order whose counting failed at completion is counted
     * here, and a refund or status change whose counting failed is counted.
     */
    public function recordOrderEdit(Order $order): void
    {
        if (!$order->id || !$order->isCompleted) {
            return;
        }
        // Still linked to its visitor: counting it at completion failed, in every test (R16-L1) or in one of them
        // (R17-R2). The tests that have it are skipped.
        if ($this->getCartVisitorId((int) $order->id) !== null) {
            $this->recordOrder($order);
        }
        $rows = $this->getOrderRows((int) $order->id);
        if ($rows === []) {
            return;
        }
        // A status change that wasn't recorded (the table was locked, or Commerce fired no event: it can't when the
        // order's customer was deleted) is put right too (R18-O4)
        $this->recordStatusChange($order);
        $rows = $this->getOrderRows((int) $order->id);

        $amounts = self::orderAmounts($order);
        // Refunds too: one made while the plugin's tables were locked wasn't counted, and isn't made again (R16-J2)
        $columns = [
            'amountNet' => $amounts['net'],
            'amountTotal' => $amounts['total'],
        ] + self::refundedColumns($amounts['net'], $amounts['total'], ...$this->refundedAmount((int) $order->id));
        foreach ($rows as $row) {
            $this->countMissedPurchase($row);
            $unchanged = true;
            foreach ($columns as $column => $value) {
                $unchanged = $unchanged && round((float) $row[$column], 4) === round((float) $value, 4);
            }
            if ($unchanged || $this->getAdjustableTest((int) $row['testId'], (string) $row['variant']) === null) {
                continue;
            }
            $this->updateRow((int) $row['id'], $columns);
        }
    }

    /**
     * An order row whose purchase wasn't counted because counting it failed (countAsPurchase): its visitor has no
     * order counted as a purchase in the test
     *
     * @param array<string, mixed> $row
     */
    private function countMissedPurchase(array $row): void
    {
        $testId = (int) $row['testId'];
        if ($row['excluded'] || ($row['countsAsPurchase'] && $this->hasPurchase($testId, (string) $row['visitorId']))) {
            return;
        }
        // Marked as the buyer's purchase, but never counted: the connection was lost in between (R19-Q9)
        $marked = (bool) $row['countsAsPurchase'];
        $isBuyer = !$marked && (new Query())
            ->from(self::ORDERS_TABLE)
            ->where(['testId' => $testId, 'visitorId' => $row['visitorId'], 'countsAsPurchase' => true])
            ->exists();
        $test = $isBuyer ? null : $this->getAdjustableTest($testId, (string) $row['variant']);
        $visitor = $test ? VisitorRecord::findOne(['testId' => $testId, 'visitorId' => $row['visitorId']]) : null;
        if ($test === null || $visitor === null) {
            return;
        }
        $goal = ABTestCraft::getInstance()->goals->getGoalByTestAndType($testId, Goal::TYPE_PURCHASE);
        $date = DateTimeHelper::toDateTime($row['dateOrdered']) ?: null;
        $this->countAsPurchase($test, $visitor, $goal, $row['orderId'] !== null ? (int) $row['orderId'] : null, $date);
    }

    /** Whether the results have a purchase by this visitor (TrackingService's claim on it) */
    private function hasPurchase(int $testId, string $visitorId): bool
    {
        return (new Query())
            ->from('{{%abtestcraft_visitor_goals}}')
            ->where(['testId' => $testId, 'visitorId' => $visitorId, 'goalType' => Goal::TYPE_PURCHASE])
            ->exists();
    }

    /**
     * An order moved to another status: one the settings exclude stops
     * counting, and moving back out counts it again (while its test runs).
     * A visitor whose only counted order stops counting is no longer a buyer.
     */
    public function recordStatusChange(Order $order, ?array $excludedStatuses = null): void
    {
        if (!$order->id) {
            return;
        }
        $excluded = $this->isExcludedStatus($order, $excludedStatuses);

        foreach ($this->getOrderRows((int) $order->id) as $row) {
            if ((bool) $row['excluded'] === $excluded) {
                continue;
            }
            $test = $this->getAdjustableTest((int) $row['testId'], (string) $row['variant']);
            $visitor = $test ? VisitorRecord::findOne(['testId' => $test->id, 'visitorId' => $row['visitorId']]) : null;
            if ($test === null || $visitor === null) {
                continue;
            }

            if ($excluded) {
                // All of it or nothing: if any of it fails (a table locked), the order still says it counts, as the
                // results do, and its next save tries again (recordOrderEdit). Half of it left a buyer in the
                // results for good, and counted them twice when the order was put back (R19-Q7)
                SegmentsService::retried(fn() => Craft::$app->getDb()->transaction(
                    fn() => $this->stopCounting($test, $visitor, $row)
                ));
                ABTestCraft::getInstance()->tracking->queueRulesCheck($test);
            } else {
                $this->updateRow((int) $row['id'], ['excluded' => false]);
                $goal = ABTestCraft::getInstance()->goals->getGoalByTestAndType((int) $test->id, Goal::TYPE_PURCHASE);
                $date = DateTimeHelper::toDateTime($row['dateOrdered']) ?: null;
                $orderId = $row['orderId'] !== null ? (int) $row['orderId'] : null;
                $this->countAsPurchase($test, $visitor, $goal, $orderId, $date);
            }
        }
    }

    /**
     * An order in a test that no longer counts (see recordStatusChange, which runs this in a transaction)
     *
     * @param array<string, mixed> $row
     */
    private function stopCounting(Test $test, VisitorRecord $visitor, array $row): void
    {
        $tracking = ABTestCraft::getInstance()->tracking;
        $this->updateRow((int) $row['id'], ['excluded' => true, 'countsAsPurchase' => false]);

        // Out of the "all events" total, when that counts every order
        $date = DateTimeHelper::toDateTime($row['dateOrdered']) ?: new DateTime();
        $tracking->takeBackEvent($test, $visitor, Goal::TYPE_PURCHASE, $date);
        if (!$row['countsAsPurchase']) {
            return;
        }

        // Another counted order keeps them a buyer
        $otherId = (new Query())
            ->select(['id'])
            ->from(self::ORDERS_TABLE)
            ->where(['testId' => $test->id, 'visitorId' => $row['visitorId'], 'excluded' => false])
            ->andWhere(['not', ['id' => $row['id']]])
            ->orderBy(['dateOrdered' => SORT_ASC])
            ->scalar();
        if ($otherId) {
            $this->updateRow((int) $otherId, ['countsAsPurchase' => true]);
        } else {
            $tracking->takeBackConversion($test, $visitor, Goal::TYPE_PURCHASE);
        }
    }

    /**
     * Queue the recheck of orders in tests when "Don't count orders with these statuses" changed: on the settings
     * page or by a deploy ($changed), or in `config/abtestcraft.php`, which only the once-a-minute check notices.
     * What counts is the setting the site runs with, the config file's over the project config's (R17-R1).
     *
     * @param string[]|null $before What the setting was, when a change is reported: what orders were counted with
     *     if they haven't been checked against a setting yet (the first change after updating)
     */
    public function queueExcludedStatusesRecheck(bool $changed = false, ?array $before = null): void
    {
        if (!$this->isCommerceInstalled()) {
            return;
        }
        $state = ABTestCraft::getInstance()->state;
        if ($state->get(self::CHECKED_STATUSES_KEY) === null) {
            $state->set(self::CHECKED_STATUSES_KEY, (string) json_encode(self::statusList(
                $before ?? ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses
            )));
            if (!$changed) {
                return;
            }
        }
        if (!$changed && !$this->excludedStatusesChanged()) {
            return;
        }
        // Once: a settings save reports the change at three project config paths at once, and the once-a-minute
        // check finds it until the job has run (and again an hour later, if it failed)
        $queued = (int) $state->get(self::RECHECK_QUEUED_KEY);
        if ($queued > 0 && time() - $queued < ($changed ? 5 : 3600)) {
            return;
        }
        $state->set(self::RECHECK_QUEUED_KEY, (string) time());
        QueuedJobs::push(new RecheckExcludedStatusesJob());
    }

    /**
     * Recheck orders in tests against the excluded statuses the site runs with, if they were last checked against
     * others (the queued job)
     */
    public function recheckExcludedStatusesIfChanged(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $mutex = Craft::$app->getMutex();
        $lock = 'abtestcraft-excluded-statuses';
        if (!$this->isCommerceInstalled() || !$mutex->acquire($lock, 15)) {
            return;
        }
        try {
            $after = self::statusList(ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses);
            $checked = $state->get(self::CHECKED_STATUSES_KEY);
            if ($checked !== null) {
                $before = self::statusList((array) json_decode($checked, true));
                if ($before !== $after && !$this->recheckExcludedStatuses($before, $after)) {
                    return; // the once-a-minute check queues it again in an hour
                }
            }
            $state->set(self::CHECKED_STATUSES_KEY, (string) json_encode($after));
            $state->set(self::RECHECK_QUEUED_KEY, '');
        } finally {
            $mutex->release($lock);
        }
    }

    private function excludedStatusesChanged(): bool
    {
        $checked = ABTestCraft::getInstance()->state->get(self::CHECKED_STATUSES_KEY);

        return $checked !== null && self::statusList((array) json_decode($checked, true))
            !== self::statusList(ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses);
    }

    /**
     * @param array<mixed> $statuses
     * @return string[] Sorted, without duplicates
     */
    private static function statusList(array $statuses): array
    {
        $list = array_values(array_unique(array_filter($statuses, 'is_string')));
        sort($list);

        return $list;
    }

    /**
     * "Don't count orders with these statuses" changed (on the settings page or by a deploy): orders already in
     * running and paused tests whose status was added or removed stop or start counting, as if they had just moved
     * into that status (R16-G1). Ended tests keep their results.
     *
     * @param string[] $before Status UIDs
     * @param string[] $after
     * @return bool Whether every order could be rechecked
     */
    public function recheckExcludedStatuses(array $before, array $after): bool
    {
        $changed = array_values(array_unique(array_merge(array_diff($before, $after), array_diff($after, $before))));
        if ($changed === [] || !$this->isCommerceInstalled()) {
            return true;
        }
        $statusIds = (new Query())
            ->select(['id'])
            ->from('{{%commerce_orderstatuses}}')
            ->where(['uid' => $changed])
            ->column();
        if ($statusIds === []) {
            return true;
        }
        $orderIds = (new Query())
            ->select(['o.orderId'])
            ->distinct()
            ->from(self::ORDERS_TABLE . ' o')
            ->innerJoin('{{%abtestcraft_tests}} t', '[[t.id]] = [[o.testId]]')
            ->innerJoin('{{%commerce_orders}} co', '[[co.id]] = [[o.orderId]]')
            ->where(['t.status' => [Test::STATUS_RUNNING, Test::STATUS_PAUSED], 'co.orderStatusId' => $statusIds])
            ->column();
        // One at a time, each read just before it's judged: staff change statuses while this runs, and an order read
        // with a hundred others was judged by the status it had then (R18-JE1)
        $done = true;
        foreach (array_map('intval', $orderIds) as $orderId) {
            try {
                $this->withCurrentOrder($orderId, fn(Order $order) => $this->recordStatusChange($order, $after));
            } catch (\Throwable $e) {
                $done = false;
                FailOpen::log("Rechecking the status of order #{$orderId}", $e);
            }
        }

        return $done;
    }

    /**
     * Count an add to cart for the visitor's running tests with that goal
     * (the visitor's own site request)
     *
     * @return int The number of tests that counted it
     */
    public function recordAddToCart(Order $order): int
    {
        if (!VisitorRequest::isOwn()) {
            return 0;
        }

        $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        if ($visitorId === null || ABTestCraft::getInstance()->visitorFilter->shouldExcludeRequest()) {
            return 0;
        }

        $counted = 0;
        foreach ($this->getVisitorTests($visitorId, Goal::TYPE_ADD_TO_CART, $order) as [$test, $visitor, $goal]) {
            $tracking = ABTestCraft::getInstance()->tracking;
            if ($tracking->recordVisitorConversion($test, $visitor, Goal::TYPE_ADD_TO_CART, $goal->id, null, true)) {
                $counted++;
            }
        }

        return $counted;
    }

    /**
     * Whether Commerce's "line item added" event is an add: a new line item,
     * or more of one already in the cart than it had when saved
     */
    private function isAnAdd(Event $event): bool
    {
        $lineItem = $event->lineItem ?? null;
        if (($event->isNew ?? true) || !is_object($lineItem) || empty($lineItem->id)) {
            return true;
        }
        $saved = (new Query())->select(['qty'])->from('{{%commerce_lineitems}}')
            ->where(['id' => $lineItem->id])->scalar();

        return $saved === false || (int) $lineItem->qty > (int) $saved;
    }

    /**
     * When a test ends, its orders keep their amounts but lose the link to
     * the Commerce order (and so to a customer). Refunds stop counting then.
     */
    public function forgetOrdersOfTest(Test $test): void
    {
        try {
            Db::update(self::ORDERS_TABLE, ['orderId' => null], ['testId' => (int) $test->id]);
        } catch (\Throwable $e) {
            Craft::error("Clearing the order links of test '{$test->handle}' failed: " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * A Commerce order was deleted: its rows keep their amounts, without the link
     */
    public function forgetOrder(int $orderId): void
    {
        Db::update(self::ORDERS_TABLE, ['orderId' => null], ['orderId' => $orderId]);
        Db::delete(self::CARTS_TABLE, ['orderId' => $orderId]);
    }

    /**
     * A visitor withdrew consent: their carts are no longer linked, so an
     * order completed later (in a webhook) isn't credited to them
     */
    public function forgetVisitor(string $visitorId): void
    {
        try {
            Db::delete(self::CARTS_TABLE, ['visitorId' => $visitorId]);
        } catch (\Throwable $e) {
            Craft::error('Removing a visitor\'s cart links failed: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Garbage collection: cart links unchanged for 90 days
     *
     * @return int The number removed
     */
    public function deleteStaleCartLinks(): int
    {
        $cutoff = (new DateTime())->modify('-' . self::CART_LINK_DAYS . ' days');

        return Db::delete(self::CARTS_TABLE, ['<', 'dateUpdated', Db::prepareDateForDb($cutoff)]);
    }

    /**
     * An order's value, both ways: products after discounts, without tax and
     * shipping ("net"), and the order total. Floored at zero.
     *
     * @return array{net: float, total: float}
     */
    public static function orderAmounts(Order $order): array
    {
        $total = (float) $order->getTotalPrice();
        // Tax included in the shipping price is in both the included tax and the shipping cost: taken off once
        $net = $total - (float) $order->getTotalTax() - (float) $order->getTotalTaxIncluded()
            - (float) $order->getTotalShippingCost() + self::shippingTaxIncluded($order);

        return [
            'net' => round(max(0.0, $net), 4),
            'total' => round(max(0.0, $total), 4),
        ];
    }

    /**
     * The part of an order's included tax that's on its shipping, from tax rates that are included in the
     * price and apply to shipping: all of a rate on shipping only, and the shipping's share of a rate on a
     * line item's price and shipping, or on the order total. Also when Commerce removed that tax (for a buyer
     * abroad, or with a valid VAT ID): it adds the removal as a negative discount made from the tax rate,
     * worked out before those discounts, so its shipping part is shipping, not products (R14-D2).
     */
    private static function shippingTaxIncluded(Order $order): float
    {
        $isRemoval = static fn($adjustment): bool => $adjustment->type === 'discount'
            && is_array($adjustment->sourceSnapshot)
            && !empty($adjustment->sourceSnapshot['include'])
            && isset($adjustment->sourceSnapshot['rate'], $adjustment->sourceSnapshot['taxable']);
        // The removals, which weren't in the amounts the tax was worked out on
        $removedOnOrder = 0.0;
        $removedOnItem = [];
        foreach ($order->getAdjustments() as $adjustment) {
            if ($isRemoval($adjustment)) {
                $item = $adjustment->getLineItem();
                if ($item === null) {
                    $removedOnOrder += (float) $adjustment->amount;
                } else {
                    $removedOnItem[spl_object_id($item)] = ($removedOnItem[spl_object_id($item)] ?? 0.0)
                        + (float) $adjustment->amount;
                }
            }
        }

        $amount = 0.0;
        foreach ($order->getAdjustments() as $adjustment) {
            $removed = $isRemoval($adjustment);
            if (!$removed && ($adjustment->type !== 'tax' || !$adjustment->included)) {
                continue;
            }
            // Removed tax is a negative amount: its shipping part is added back
            $tax = $removed ? -(float) $adjustment->amount : (float) $adjustment->amount;
            $taxable = is_array($adjustment->sourceSnapshot) ? ($adjustment->sourceSnapshot['taxable'] ?? null) : null;
            if ($taxable === 'shipping' || $taxable === 'order_total_shipping') {
                $amount += $tax;
            } elseif ($taxable === 'order_total_price') {
                // On products, discounts and shipping together: the shipping's share (R13-D1)
                $shipping = (float) $order->getTotalShippingCost();
                $base = (float) $order->getItemSubtotal() + (float) $order->getTotalDiscount() + $shipping
                    - $removedOnOrder - array_sum($removedOnItem);
                if ($base > 0 && $shipping > 0) {
                    $amount += $tax * $shipping / $base;
                }
            } elseif ($taxable === 'price_shipping' && ($item = $adjustment->getLineItem()) !== null) {
                $base = (float) $item->getTaxableSubtotal('price_shipping')
                    - ($removedOnItem[spl_object_id($item)] ?? 0.0);
                if ($base > 0) {
                    $amount += $tax * (float) $item->getShippingCost() / $base;
                }
            }
        }

        return $amount;
    }

    /**
     * The currency an order's totals are in: its store's (an order's own
     * currency field can be left at the primary store's when code creates
     * orders itself)
     */
    public static function orderCurrency(Order $order): string
    {
        try {
            $currency = (string) $order->getStore()->getCurrency();
        } catch (\Throwable) {
            $currency = '';
        }

        return mb_substr($currency !== '' ? $currency : (string) $order->currency, 0, 3);
    }

    /**
     * The amount column for the "Revenue counts" setting
     *
     * @return array{string, string} the amount and refunded columns
     */
    public static function amountColumns(?string $revenueCounts = null): array
    {
        $revenueCounts ??= ABTestCraft::getInstance()->getSettings()->revenueCounts;

        return $revenueCounts === Settings::REVENUE_TOTAL
            ? ['amountTotal', 'refundedTotal']
            : ['amountNet', 'refundedNet'];
    }

    /**
     * For the new-test form's estimate: what the buyers of a site's store
     * spent over the last 90 days, measured as the results measure it
     * (the "Revenue counts" setting, excluded statuses and Dummy-gateway
     * orders left out, each buyer's spend capped at the 99th percentile).
     * Null without Commerce or a store for the site; mean and sd are null
     * with fewer than ESTIMATE_MIN_ORDERS orders.
     *
     * @return array{currency: string, orders: int, buyers: int, mean: ?float, sd: ?float}|null
     */
    public function getBuyerSpend(int $siteId): ?array
    {
        if (!$this->isCommerceInstalled()) {
            return null;
        }

        try {
            $commerce = Commerce::getInstance();
            $store = $commerce->getStores()->getStoreBySiteId($siteId);
            if ($store === null) {
                return null;
            }

            $since = new DateTime(sprintf('-%d days', self::ESTIMATE_DAYS));
            $query = (new Query())
                ->select(['customerId', 'totalPrice', 'totalTax', 'totalTaxIncluded', 'totalShippingCost'])
                ->from('{{%commerce_orders}}')
                ->where(['isCompleted' => true, 'storeId' => $store->id])
                ->andWhere(['>=', 'dateOrdered', Db::prepareDateForDb($since)])
                ->orderBy(['dateOrdered' => SORT_DESC])
                ->limit(50000);

            $excluded = ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses;
            $excludedIds = [];
            foreach ($commerce->getOrderStatuses()->getAllOrderStatuses($store->id) as $status) {
                if (in_array($status->uid, $excluded, true)) {
                    $excludedIds[] = (int) $status->id;
                }
            }
            if ($excludedIds !== []) {
                $query->andWhere(['or', ['orderStatusId' => null], ['not in', 'orderStatusId', $excludedIds]]);
            }
            $dummyIds = [];
            foreach ($commerce->getGateways()->getAllGateways() as $gateway) {
                if (is_a($gateway, self::DUMMY_GATEWAY)) {
                    $dummyIds[] = (int) $gateway->id;
                }
            }
            if ($dummyIds !== []) {
                $query->andWhere(['or', ['gatewayId' => null], ['not in', 'gatewayId', $dummyIds]]);
            }

            $countsTotal = ABTestCraft::getInstance()->getSettings()->revenueCounts === Settings::REVENUE_TOTAL;
            $spend = [];
            $orders = 0;
            foreach ($query->each(1000) as $row) {
                $total = (float) $row['totalPrice'];
                // For an estimate: tax included in shipping prices is taken off twice here (see orderAmounts())
                $amount = $countsTotal ? $total : $total - (float) $row['totalTax']
                    - (float) $row['totalTaxIncluded'] - (float) $row['totalShippingCost'];
                // Orders without a customer count as a buyer each
                $buyer = $row['customerId'] !== null ? 'c' . $row['customerId'] : 'o' . $orders;
                $spend[$buyer] = ($spend[$buyer] ?? 0.0) + max(0.0, $amount);
                $orders++;
            }

            $result = [
                'currency' => mb_substr((string) $store->getCurrency(), 0, 3),
                'orders' => $orders,
                'buyers' => count($spend),
                'mean' => null,
                'sd' => null,
            ];
            if ($orders < self::ESTIMATE_MIN_ORDERS) {
                return $result;
            }

            $values = array_values($spend);
            $capPercentile = ABTestCraft::getInstance()->stats->revenueCapPercentile;
            $cap = $capPercentile !== null ? Statistics::percentile($values, $capPercentile) : null;
            $group = ['n' => 0, 'sum' => 0.0, 'sumSq' => 0.0];
            foreach ($values as $value) {
                $value = $cap !== null ? min($value, $cap) : $value;
                $group['n']++;
                $group['sum'] += $value;
                $group['sumSq'] += $value * $value;
            }
            $moments = Statistics::moments($group);
            $result['mean'] = round($moments['mean'], 2);
            $result['sd'] = round(sqrt($moments['variance']), 2);

            return $result;
        } catch (\Throwable $e) {
            Craft::warning('Reading the store\'s orders for the estimate failed: ' . $e->getMessage(), __METHOD__);
            return null;
        }
    }

    /**
     * The currency of the store that serves a site (null without Commerce or a store)
     */
    public function getSiteCurrency(int $siteId): ?string
    {
        if (!$this->isCommerceInstalled() || $siteId <= 0) {
            return null;
        }
        try {
            $currency = (string) Commerce::getInstance()->getStores()->getStoreBySiteId($siteId)?->getCurrency();
        } catch (\Throwable) {
            return null;
        }

        return $currency !== '' ? mb_substr($currency, 0, 3) : null;
    }

    /**
     * Completed orders in the store that serves a site, since a date (0 without Commerce or a store)
     */
    public function countStoreOrdersSince(int $siteId, DateTime $since): int
    {
        if (!$this->isCommerceInstalled()) {
            return 0;
        }
        try {
            $store = Commerce::getInstance()->getStores()->getStoreBySiteId($siteId);
            if ($store === null) {
                return 0;
            }

            return (int) (new Query())
                ->from('{{%commerce_orders}}')
                ->where(['isCompleted' => true, 'storeId' => $store->id])
                ->andWhere(['>=', 'dateOrdered', Db::prepareDateForDb($since)])
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Get help's diagnostics: Commerce's version, stores and currencies, and
     * how many carts and orders are linked to tests (counts only)
     *
     * @return string[]
     */
    public function getDiagnosticLines(): array
    {
        if (!$this->isCommerceInstalled()) {
            $orders = (int) (new Query())->from(self::ORDERS_TABLE)->count();
            $state = $this->isSwitchedOff() ? 'installed, switched off' : 'not installed';
            return ["- {$state}" . ($orders ? " ({$orders} orders kept in test results)" : '')];
        }

        $commerce = Commerce::getInstance();
        $currencies = array_map(
            fn($store) => (string) $store->getCurrency(),
            $commerce->getStores()->getAllStores()->all()
        );
        $orders = (new Query())
            ->select([
                'tests' => 'COUNT(DISTINCT [[testId]])',
                'orders' => 'COUNT(*)',
                'excluded' => 'SUM(CASE WHEN [[excluded]] THEN 1 ELSE 0 END)',
            ])
            ->from(self::ORDERS_TABLE)
            ->one();
        $since = Db::prepareDateForDb(new DateTime('-1 day'));
        $recentCarts = (new Query())->from(self::CARTS_TABLE)->where(['>=', 'dateUpdated', $since])->count();

        return [
            '- Commerce ' . $commerce->getVersion() . ', ' . count($currencies) . ' store'
                . (count($currencies) === 1 ? '' : 's') . ' (' . implode(', ', $currencies) . ')',
            '- Carts linked to test visitors: ' . (new Query())->from(self::CARTS_TABLE)->count()
                . ', in the last day: ' . $recentCarts,
            '- Orders counted: ' . (int) ($orders['orders'] ?? 0) . ' in ' . (int) ($orders['tests'] ?? 0) . ' tests ('
                . (int) ($orders['excluded'] ?? 0) . ' with a status that doesn\'t count), in the last day: '
                . (new Query())->from(self::ORDERS_TABLE)->where(['>=', 'dateCreated', $since])->count(),
        ];
    }

    /**
     * The settings page's Commerce section: each store, its currency and
     * sites, and its order statuses
     *
     * @return array<int, array{name: string, currency: string, sites: string[],
     *     statuses: array<int, array{uid: string, name: string, color: string}>}>
     */
    public function getStoresForSettings(): array
    {
        if (!$this->isCommerceInstalled()) {
            return [];
        }

        try {
            $commerce = Commerce::getInstance();
            $sitesByStore = [];
            foreach ($commerce->getStores()->getAllSiteStores() as $siteStore) {
                $site = Craft::$app->getSites()->getSiteById((int) $siteStore->siteId);
                if ($site !== null) {
                    $sitesByStore[(int) $siteStore->storeId][] = $site->getName();
                }
            }

            $stores = [];
            foreach ($commerce->getStores()->getAllStores() as $store) {
                $statuses = [];
                foreach ($commerce->getOrderStatuses()->getAllOrderStatuses($store->id) as $status) {
                    $statuses[] = [
                        'uid' => (string) $status->uid,
                        'name' => (string) $status->name,
                        'color' => (string) $status->color,
                    ];
                }
                $stores[] = [
                    'name' => (string) $store->getName(),
                    'currency' => mb_substr((string) $store->getCurrency(), 0, 3),
                    'sites' => $sitesByStore[(int) $store->id] ?? [],
                    'statuses' => $statuses,
                ];
            }

            return $stores;
        } catch (\Throwable $e) {
            Craft::warning('Reading Commerce\'s stores failed: ' . $e->getMessage(), __METHOD__);
            return [];
        }
    }

    /**
     * Make this order the one that makes the visitor a buyer, unless another
     * counted order already does, and count the Purchases conversion. Repeat
     * orders still count in the "all events" total when the counting mode
     * counts every conversion.
     */
    private function countAsPurchase(
        Test $test,
        VisitorRecord $visitor,
        ?Goal $goal,
        ?int $orderId,
        ?DateTime $date,
    ): void {
        $hasBuyerOrder = (new Query())
            ->from(self::ORDERS_TABLE)
            ->where(['testId' => $test->id, 'visitorId' => $visitor->visitorId, 'countsAsPurchase' => true])
            ->exists();
        $where = ['testId' => $test->id, 'orderId' => $orderId];
        $flagged = !$hasBuyerOrder && $orderId !== null;
        if ($flagged) {
            Db::update(self::ORDERS_TABLE, ['countsAsPurchase' => true], $where);
        }

        $counted = ABTestCraft::getInstance()->tracking->recordVisitorConversion(
            $test,
            $visitor,
            Goal::TYPE_PURCHASE,
            $goal?->id,
            $date,
            true
        );
        // The conversion failed (its tables locked): not a buyer either, so the results agree, and the order's
        // next save counts it (recordOrderEdit) (R15-J3-3)
        if (!$counted && $flagged && $test->isVersionActive((string) $visitor->variant)) {
            Db::update(self::ORDERS_TABLE, ['countsAsPurchase' => false], $where);
        }
    }

    /**
     * The running tests a visitor is in that have an enabled goal of a type,
     * on a site of the order's store, and where their version still counts
     *
     * @return array<int, array{Test, VisitorRecord, Goal}>
     */
    private function getVisitorTests(string $visitorId, string $goalType, Order $order): array
    {
        $assignment = ABTestCraft::getInstance()->assignment;
        $find = static fn() => VisitorRecord::find()->where(['visitorId' => $visitorId])->all();
        // (A cart can be somebody else's than whose request this is)
        $visitors = $visitorId === $assignment->getVisitorId() ? $assignment->findVisitor($find) : $find();
        if ($visitors === []) {
            return [];
        }

        $siteIds = $this->getStoreSiteIds($order);
        $found = [];
        /** @var VisitorRecord $visitor */
        foreach ($visitors as $visitor) {
            $test = $this->getCountingTest((int) $visitor->testId, (string) $visitor->variant);
            if ($test === null || ($siteIds !== null && !in_array((int) $test->siteId, $siteIds, true))) {
                continue;
            }
            $goal = ABTestCraft::getInstance()->goals->getGoalByTestAndType((int) $test->id, $goalType);
            if ($goal === null || !$goal->isEnabled) {
                continue;
            }
            $found[] = [$test, $visitor, $goal];
        }

        return $found;
    }

    /**
     * A test that's running and still counts a version: a variant the
     * guardrail switched off keeps the results it had then
     */
    private function getCountingTest(int $testId, string $variant): ?Test
    {
        $test = ABTestCraft::getInstance()->tests->getTestById($testId);
        if ($test === null || !$test->isRunning() || !$test->isVersionActive($variant)) {
            return null;
        }

        return $test;
    }

    /**
     * The test an order it already counted can still change in (a refund, a
     * cancellation, an edit): running, or paused, which hasn't ended it, also
     * while it's in the trash, from which it can be restored and resumed
     * (R13-D2). Its results are final once it ends.
     */
    private function getAdjustableTest(int $testId, string $variant): ?Test
    {
        $test = ABTestCraft::getInstance()->tests->getTestById($testId);
        $live = [Test::STATUS_RUNNING, Test::STATUS_PAUSED];
        if ($test === null || !in_array($test->status, $live, true)) {
            return null;
        }

        // A variant the guardrail switched off keeps its numbers as they were
        return $test->isVersionActive($variant) ? $test : null;
    }

    /**
     * IDs of the sites the order's store serves (null if unknown: no filter)
     *
     * @return int[]|null
     */
    private function getStoreSiteIds(Order $order): ?array
    {
        if (!$order->storeId) {
            return null;
        }

        return Commerce::getInstance()->getStores()->getAllSiteStores()
            ->filter(fn($siteStore) => (int) $siteStore->storeId === (int) $order->storeId)
            ->map(fn($siteStore) => (int) $siteStore->siteId)
            ->values()
            ->all();
    }

    private function getCartVisitorId(int $orderId): ?string
    {
        $visitorId = (new Query())
            ->select(['visitorId'])
            ->from(self::CARTS_TABLE)
            ->where(['orderId' => $orderId])
            ->scalar();

        return is_string($visitorId) && $visitorId !== '' ? $visitorId : null;
    }

    /**
     * What's been refunded of an order, and what was paid, in the store's
     * currency (a transaction's amount, not its payment amount): its
     * successful refund transactions, plus one not saved yet when its event
     * fired, and its successful purchases and captures
     *
     * @return array{0: float, 1: float} Refunded, paid
     */
    private function refundedAmount(int $orderId, ?Transaction $pending = null): array
    {
        $refunded = 0.0;
        $paid = 0.0;
        $seen = false;
        foreach (Commerce::getInstance()->getTransactions()->getAllTransactionsByOrderId($orderId) as $transaction) {
            $seen = $seen || ($pending?->id !== null && (int) $transaction->id === (int) $pending->id);
            if ($transaction->status !== 'success') {
                continue;
            }
            if ($transaction->type === 'refund') {
                $refunded += abs((float) $transaction->amount);
            } elseif ($transaction->type === 'purchase' || $transaction->type === 'capture') {
                $paid += (float) $transaction->amount;
            }
        }
        if ($pending !== null && !$seen && $pending->status === 'success' && $pending->id === null) {
            $refunded += abs((float) $pending->amount);
        }

        return [round($refunded, 4), round($paid, 4)];
    }

    /**
     * The refunded columns for an order's value: never more than it, and
     * "products after discounts" down by the same share of the order. A
     * refund of what was paid beyond the order's value (an item taken off a
     * paid order, a payment taken twice) leaves its value as it is (R14-D1)
     *
     * @return array{refundedTotal: float, refundedNet: float}
     */
    private static function refundedColumns(float $net, float $total, float $refunded, float $paid = 0.0): array
    {
        $refundedTotal = min($total, max(0.0, $refunded - max(0.0, $paid - $total)));

        return [
            'refundedTotal' => $refundedTotal,
            'refundedNet' => $total > 0 ? min($net, round($refundedTotal * $net / $total, 4)) : 0.0,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getOrderRows(int $orderId): array
    {
        return (new Query())->from(self::ORDERS_TABLE)->where(['orderId' => $orderId])->all();
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function updateRow(int $id, array $columns): void
    {
        $columns['dateUpdated'] = Db::prepareDateForDb(new DateTime());
        Db::update(self::ORDERS_TABLE, $columns, ['id' => $id], [], false);
    }

    /**
     * Whether the order's status is one the settings say not to count
     */
    private function isExcludedStatus(Order $order, ?array $excluded = null): bool
    {
        $excluded ??= ABTestCraft::getInstance()->getSettings()->excludedOrderStatuses;
        if ($excluded === []) {
            return false;
        }
        $uid = $order->getOrderStatus()?->uid;

        return $uid !== null && in_array($uid, $excluded, true);
    }

    /**
     * An order paid with Commerce's Dummy gateway. Its gateway alone says so only when the buyer completed it
     * themselves (nothing to pay, so no transaction): an order staff finish without choosing a gateway gets the
     * first enabled one, which can be Dummy, though nothing was paid with it (R19-JI-F1).
     */
    private function isDummyGatewayOrder(Order $order): bool
    {
        if (VisitorRequest::isOwn() && is_a($order->getGateway(), self::DUMMY_GATEWAY)) {
            return true;
        }
        foreach ($order->getTransactions() as $transaction) {
            if ($transaction->status === 'success' && is_a($transaction->getGateway(), self::DUMMY_GATEWAY)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any of the line items added to a cart is in it: not when saving the cart was undone (R18-O2)
     *
     * @param object[] $added
     */
    private function areInTheCart(Order $order, array $added): bool
    {
        foreach ($added as $lineItem) {
            $saved = empty($lineItem->id) ? false : (new Query())->select(['qty'])->from('{{%commerce_lineitems}}')
                ->where(['id' => $lineItem->id, 'orderId' => $order->id])->scalar();
            if ($saved !== false && $saved !== null && (int) $saved >= (int) $lineItem->qty) {
                return true;
            }
        }

        return false;
    }

    /**
     * Count something about an order once its save has committed, from the order as it is in the database then. The
     * object the event came with can be out of date by that time (staff changed the order again), or hold changes
     * that were undone (a savepoint rolled back) (R18-O2, R18-O3).
     *
     * @param callable(Order): mixed $work
     */
    private function guardCount(int $orderId, string $what, callable $work): void
    {
        $this->guard($orderId, $what, fn() => $this->withCurrentOrder($orderId, $work), true);
    }

    /**
     * @param callable(Order): mixed $work
     */
    private function withCurrentOrder(int $orderId, callable $work): void
    {
        // Most orders aren't in a test: nothing to lock or read
        if (
            $this->getOrderRows($orderId) === []
            && $this->getCartVisitorId($orderId) === null
            && !$this->isTestVisitor()
        ) {
            return;
        }
        $this->oneAtATime($orderId, function () use ($orderId, $work) {
            $order = Order::find()->id($orderId)->status(null)->one();
            if ($order instanceof Order) {
                $work($order);
            }
        });
    }

    /**
     * Changes to the same order are counted one after the other, so the last one to be counted has seen them all
     * (R18-JE1). Without the lock after a few seconds it's counted all the same.
     */
    private function oneAtATime(int $orderId, callable $work): void
    {
        $mutex = Craft::$app->getMutex();
        $lock = "abtestcraft-order-$orderId";
        $locked = $mutex->acquire($lock, 3);
        try {
            $work();
        } finally {
            if ($locked) {
                $mutex->release($lock);
            }
        }
    }

    /**
     * Run a handler without letting a failure reach Commerce, even inside its
     * database transaction (see FailOpen). Orders are named by ID only, so logs
     * (and Get help) hold no customer details. Counting ($afterCommit) waits
     * for the order's save to commit (R17-K1).
     */
    private function guard(mixed $orderId, string $what, callable $handler, bool $afterCommit = false): void
    {
        $id = is_numeric($orderId) ? (int) $orderId : '?';
        if ($afterCommit) {
            FailOpen::afterCommit("{$what} for order #{$id}", $handler);

            return;
        }
        FailOpen::run("{$what} for order #{$id}", $handler);
    }
}
