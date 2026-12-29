<?php

namespace App\Services\Refunds;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderRefundItem;
use App\Models\OrderRefundPayment;
use App\Models\OrderTimeline;
use App\Models\Payment;
use App\Models\ReturnRequest;
use App\Services\CurrencyConverter;
use App\Services\CurrencyPrecision;
use App\Support\OrderShippingCharges;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * BigCommerce-style order refunds (Orders > Refund in the control panel,
 * V3 payment_actions/refund_quotes and refunds in the API).
 *
 * A refund covers any mix of:
 *  - PRODUCT  quantity of an order line (at its unit price),
 *  - SHIPPING amount of the shipping charge,
 *  - HANDLING amount of the handling fee,
 *  - ORDER    an order-level amount not tied to a line,
 * or "all remaining" (every unrefunded line, shipping and handling).
 *
 * The refund total is capped at the funds still available on the order
 * (BigCommerce "adjustment"), rounded to what a payment provider can pay
 * ("rounding"), and may be replaced by a merchant override. It is paid back
 * through one or more methods: the original Stripe payment (or the void of
 * an uncaptured authorization), store credit (registered customers only),
 * or a refund made outside the platform ("custom"). Refunds are sequential:
 * the order row is locked while one is created.
 *
 * All amounts are in the order currency (orders.currency_code), which is
 * also the Stripe charge currency.
 */
class OrderRefundService
{
    public const STATUS_REFUNDED = 'Refunded';
    public const STATUS_PARTIALLY_REFUNDED = 'Partially Refunded';

    /** Orders in these statuses can never be refunded. */
    private const CLOSED_STATUSES = ['Cancelled', 'Declined', 'Incomplete'];

    /** Orders in these statuses have not been paid unless a payment was captured. */
    private const UNPAID_STATUSES = ['Awaiting Payment', 'Pending'];

    /** Stripe payment statuses whose money was captured. */
    private const CAPTURED_PAYMENT_STATUSES = ['completed', 'partially_refunded'];

    public function __construct(
        private CurrencyPrecision $precision,
        private CurrencyConverter $converter,
        private StripeRefundGateway $gateway,
    ) {
    }

    // =====================================================================
    // Refundable state
    // =====================================================================

    /**
     * What can still be refunded on the order (the refund page before any
     * amount is chosen): customer details, order summary, lines, shipping,
     * handling, funds available, and whether the order can be refunded.
     */
    public function refundable(Order $order): array
    {
        $state = $this->state($order);

        return [
            'orderId'         => $order->public_id,
            'orderNumber'     => $order->order_number,
            'status'          => $order->status,
            'currencyCode'    => $order->currency_code,
            'currencySymbol'  => $order->currency_symbol,
            'decimals'        => $state['decimals'],
            'isRefundable'    => $state['blockedReason'] === null,
            'notRefundableReason' => $state['blockedReason'],
            'customer'        => $this->customerDetails($order),
            'summary'         => [
                'orderTotal'      => $this->out($state['totalPaid'], $state),
                'refundedAmount'  => $this->out($state['refunded'], $state),
                'availableFunds'  => $this->out($state['availableFunds'], $state),
                'shippingCost'    => $this->out($state['shipping']['total'], $state),
                'handlingFee'     => $this->out($state['handling']['total'], $state),
                'tax'             => 0.0,
                'paymentProvider' => $state['paymentProvider'],
                'paymentStatus'   => $state['payment']?->payment_status,
                'paymentMethod'   => $state['paymentDescription'],
                'orderDate'       => $order->created_at?->toDateTimeString(),
                'channel'         => $order->channel,
                'orderSource'     => $this->orderSourceLabel($order),
            ],
            'items' => array_map(fn ($line) => [
                'itemType'           => OrderRefundItem::TYPE_PRODUCT,
                'itemId'             => $line['orderItemId'],
                'orderItemId'        => $line['orderItemId'],
                'productId'          => $line['productId'],
                'name'               => $line['name'],
                'sku'                => $line['sku'],
                'quantityOrdered'    => $line['quantityOrdered'],
                'quantityRefunded'   => $line['quantityRefunded'],
                'quantityRefundable' => $line['quantityRefundable'],
                'unitPrice'          => $this->out($line['unitPrice'], $state),
            ], array_values($state['lines'])),
            'shipping' => [
                'itemType'         => OrderRefundItem::TYPE_SHIPPING,
                'total'            => $this->out($state['shipping']['total'], $state),
                'refunded'         => $this->out($state['shipping']['refunded'], $state),
                'refundable'       => $this->out($state['shipping']['refundable'], $state),
            ],
            'handling' => [
                'itemType'         => OrderRefundItem::TYPE_HANDLING,
                'total'            => $this->out($state['handling']['total'], $state),
                'refunded'         => $this->out($state['handling']['refunded'], $state),
                'refundable'       => $this->out($state['handling']['refundable'], $state),
            ],
            // BigCommerce modes: "Refund individual items", "Refund entire
            // order" (nothing refunded yet) / "Refund all remaining items",
            // and "Apply an order level refund".
            'refundModes' => [
                ['mode' => 'items', 'label' => 'Refund individual items'],
                ['mode' => 'allRemaining', 'label' => $state['refunded']->isZero() ? 'Refund entire order' : 'Refund all remaining items'],
                ['mode' => 'orderLevel', 'label' => 'Apply an order level refund'],
            ],
            'returnToStockDefault' => $this->restockDefault((int) $order->store_id),
        ];
    }

    // =====================================================================
    // Quote
    // =====================================================================

    /**
     * Price a refund without making it (BigCommerce refund quote): the lines,
     * subtotal, adjustment, rounding, total and the methods it can be paid
     * back with.
     *
     * @throws ValidationException
     */
    public function quote(Order $order, array $input): array
    {
        $state = $this->state($order);
        $quote = $this->buildQuote($state, $input);

        return $this->presentQuote($order, $state, $quote);
    }

    // =====================================================================
    // Create
    // =====================================================================

    /**
     * Make the refund: record it, pay it back through the chosen methods,
     * update the order and payment status, restock when asked, and link it
     * to a return request when given.
     *
     * @throws ValidationException when the request does not fit the order
     * @throws RefundDeclinedException when the payment provider refuses
     */
    public function create(Order $order, array $input, ?int $staffUserId = null): OrderRefund
    {
        $connection = DB::connection('tenant');
        $statusChange = null;

        $refund = $connection->transaction(function () use ($order, $input, $staffUserId, &$statusChange) {
            // Refunds on one order are sequential (BigCommerce does not
            // support concurrent refunds): lock the order row.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $state = $this->state($locked);
            $quote = $this->buildQuote($state, $input);
            $payments = $this->validatePayments($locked, $state, $quote, $input['payments'] ?? null);

            $returnRequest = $this->resolveReturnRequest($locked, $input['returnRequestId'] ?? null);
            $restock = array_key_exists('returnToStock', $input) && $input['returnToStock'] !== null
                ? (bool) $input['returnToStock']
                : $this->restockDefault((int) $locked->store_id);

            $refund = OrderRefund::create([
                'store_id'               => $locked->store_id,
                'order_id'               => $locked->id,
                'return_request_id'      => $returnRequest?->id,
                'user_id'                => $staffUserId,
                'reason'                 => $input['reason'] ?? null,
                'total_amount'           => (string) $quote['total'],
                'total_tax'              => '0',
                'uses_merchant_override' => $quote['usesMerchantOverride'],
                'returned_to_stock'      => false,
                'currency_code'          => $locked->currency_code,
            ]);

            $restocked = false;
            foreach ($quote['lines'] as $line) {
                $lineRestocked = false;
                if ($restock && $line['itemType'] === OrderRefundItem::TYPE_PRODUCT && $line['productId'] && $line['quantity'] > 0) {
                    $lineRestocked = $this->restock($locked, $line);
                    $restocked = $restocked || $lineRestocked;
                }

                OrderRefundItem::create([
                    'order_refund_id'   => $refund->id,
                    'store_id'          => $locked->store_id,
                    'order_id'          => $locked->id,
                    'item_type'         => $line['itemType'],
                    'order_item_id'     => $line['orderItemId'],
                    'product_id'        => $line['productId'],
                    'quantity'          => $line['quantity'],
                    'amount'            => (string) $line['amount'],
                    'returned_to_stock' => $lineRestocked,
                ]);
            }
            if ($restocked) {
                $refund->update(['returned_to_stock' => true]);
                \App\Services\ProductCache::bump($locked->store_id);
            }

            // Store credit and offline methods first, the gateway last: a
            // gateway failure rolls everything back and no money has moved.
            $gatewayPayment = null;
            foreach ($payments as $payment) {
                $row = OrderRefundPayment::create([
                    'order_refund_id'      => $refund->id,
                    'store_id'             => $locked->store_id,
                    'order_id'             => $locked->id,
                    'provider_id'          => $payment['providerId'],
                    'provider_description' => $payment['providerDescription'],
                    'amount'               => (string) $payment['amount'],
                    'offline'              => $payment['offline'],
                    'action'               => $payment['action'],
                    'is_declined'          => false,
                ]);

                if ($payment['providerId'] === OrderRefundPayment::PROVIDER_STORE_CREDIT) {
                    $this->addStoreCredit($locked, $payment['amount']);
                } elseif ($payment['providerId'] === OrderRefundPayment::PROVIDER_STRIPE && !$payment['offline']) {
                    $gatewayPayment = [$row, $payment];
                }
            }

            $stripePayment = $state['payment'];
            if ($gatewayPayment) {
                [$row, $payment] = $gatewayPayment;
                try {
                    if ($payment['action'] === 'void') {
                        $transactionId = $this->gateway->void(
                            $stripePayment,
                            'nts_refund_void_s' . $locked->store_id . '_o' . $locked->id
                        );
                    } else {
                        $minor = $this->converter->toMinorUnits((string) $payment['amount'], (string) $locked->currency_code);
                        $transactionId = $this->gateway->refund(
                            $stripePayment,
                            $minor,
                            // Deterministic per order, refund sequence and
                            // amount: a retried request never refunds twice.
                            'nts_refund_s' . $locked->store_id . '_o' . $locked->id
                                . '_n' . ($state['refundCount'] + 1) . '_' . $minor,
                            [
                                'order_number' => (string) $locked->order_number,
                                'refund_id'    => (string) $refund->id,
                                'store_id'     => (string) $locked->store_id,
                            ]
                        );
                    }
                } catch (\Throwable $e) {
                    Log::warning('Order refund declined by Stripe.', [
                        'store_id' => $locked->store_id,
                        'order_id' => $locked->id,
                        'error'    => $e->getMessage(),
                    ]);
                    throw new RefundDeclinedException($e->getMessage(), 0, $e);
                }
                $row->update(['transaction_id' => $transactionId]);
            }

            // Payment status of the original Stripe payment.
            if ($stripePayment && $this->isStripePayment($stripePayment)) {
                $this->updatePaymentStatus($stripePayment, $state, $payments);
            }

            // Order status: Refunded once no funds are left, otherwise
            // Partially Refunded (the status observer sends the emails).
            $remaining = $state['availableFunds']->minus($quote['total']);
            $newStatus = $this->isZero($remaining, $state) ? self::STATUS_REFUNDED : self::STATUS_PARTIALLY_REFUNDED;
            $previousStatus = $locked->status;
            if ($previousStatus !== $newStatus) {
                $locked->status = $newStatus;
                $locked->save();
                $statusChange = [$previousStatus, $newStatus];
            }

            if ($returnRequest) {
                // BigCommerce leaves the return status alone on a refund;
                // markReturnRefunded: true also sets "Item(s) Refunded".
                app(OrderReturnService::class)->applyRefund($returnRequest, $quote['lines'], !empty($input['markReturnRefunded']));
            }

            $this->recordHistory($locked, $refund, $quote, $payments, $state, $statusChange, $restocked);
            $order->setRawAttributes($locked->getAttributes(), true);

            return $refund;
        });

        return $refund->load('items', 'payments');
    }

    // =====================================================================
    // History
    // =====================================================================

    /** The refunds of the order, newest first, with their items and payments. */
    public function history(Order $order): array
    {
        $state = $this->state($order);

        return [
            'orderId'        => $order->public_id,
            'orderNumber'    => $order->order_number,
            'status'         => $order->status,
            'currencyCode'   => $order->currency_code,
            'currencySymbol' => $order->currency_symbol,
            'orderTotal'     => $this->out($state['totalPaid'], $state),
            'refundedAmount' => $this->out($state['refunded'], $state),
            'availableFunds' => $this->out($state['availableFunds'], $state),
            'refunds'        => $order->refunds()
                ->with('items.orderItem.product', 'payments')
                ->latest('id')
                ->get()
                ->map(fn (OrderRefund $refund) => $this->present($refund, $state))
                ->values()
                ->all(),
        ];
    }

    /** @var array<string, bool> tenant databases known to have the refund tables */
    private static array $tablesReady = [];

    /**
     * Whether the tenant database has the refund tables (a tenant not yet
     * migrated must still list its orders).
     */
    public static function tablesReady(): bool
    {
        $database = (string) config('database.connections.tenant.database');
        if ($database !== ':memory:' && !empty(self::$tablesReady[$database])) {
            return true;
        }
        try {
            $schema = \Illuminate\Support\Facades\Schema::connection('tenant');
            $exists = $schema->hasTable('order_refunds')
                && $schema->hasTable('order_refund_items')
                && $schema->hasTable('order_refund_payments');
        } catch (\Throwable) {
            return false;
        }
        if ($exists) {
            self::$tablesReady[$database] = true;
        }

        return $exists;
    }

    /**
     * Refund amounts and refunds of the order as history() gives them, read
     * from its loaded refunds (refunds.items.orderItem.product,
     * refunds.payments): no query per order, for the order list.
     */
    public function summaryFromLoaded(Order $order, int $decimals): array
    {
        $state = ['decimals' => $decimals];
        $refunds = $order->refunds->sortByDesc('id')->values();
        // What the customer's store credit paid is refundable too (BigCommerce
        // splits a full refund into the payment and the store credit).
        $totalPaid = $this->dec($order->total_amount)->plus($this->dec(\App\Services\Checkout\StoreCredit::usedBy($order)));
        $refunded = $refunds->reduce(
            fn (BigDecimal $sum, OrderRefund $refund) => $sum->plus($this->dec($refund->total_amount)),
            BigDecimal::zero()
        );
        // As state(): refunded in full by the earlier whole-order refund.
        if ($refunds->isEmpty() && $order->status === self::STATUS_REFUNDED) {
            $refunded = $totalPaid;
        }
        // present() reads the order id from the refund's order.
        $orderOnly = $order->withoutRelations();

        return [
            'refundedAmount' => $this->out($refunded, $state),
            'availableFunds' => $this->out($this->max0($totalPaid->minus($refunded)), $state),
            'refunds'        => $refunds->map(function (OrderRefund $refund) use ($orderOnly, $state) {
                $refund->setRelation('order', $orderOnly);

                return $this->present($refund, $state);
            })->all(),
        ];
    }

    /** One refund in the API shape (camelCase). */
    public function present(OrderRefund $refund, ?array $state = null): array
    {
        $decimals = $state['decimals'] ?? $this->precision->decimals($refund->store_id, $refund->currency_code);
        $round = fn ($value) => BigDecimal::of($this->num($value))->toScale($decimals, RoundingMode::HALF_UP)->toFloat();
        $refund->loadMissing('items.orderItem.product', 'payments');

        return [
            'id'                         => $refund->id,
            'orderId'                    => $refund->order?->public_id,
            'returnRequestId'            => $refund->return_request_id,
            'userId'                     => $refund->user_id,
            'reason'                     => $refund->reason,
            'totalAmount'                => $round($refund->total_amount),
            'totalTax'                   => $round($refund->total_tax),
            'usesMerchantOverrideValues' => (bool) $refund->uses_merchant_override,
            'returnedToStock'            => (bool) $refund->returned_to_stock,
            'currencyCode'               => $refund->currency_code,
            'createdAt'                  => $refund->created_at?->toDateTimeString(),
            'createdAtIso'               => $refund->created_at?->toIso8601String(),
            'items'                      => $refund->items->map(fn (OrderRefundItem $item) => [
                'itemType'        => $item->item_type,
                'itemId'          => $item->order_item_id,
                'productId'       => $item->product_id,
                'name'            => $item->item_type === OrderRefundItem::TYPE_PRODUCT
                    ? $item->orderItem?->product?->name
                    : $this->itemTypeLabel($item->item_type),
                'quantity'        => $item->quantity,
                'requestedAmount' => $round($item->amount),
                'returnedToStock' => (bool) $item->returned_to_stock,
            ])->values()->all(),
            'payments'                   => $refund->payments->map(fn (OrderRefundPayment $payment) => [
                'id'                  => $payment->id,
                'providerId'          => $payment->provider_id,
                'providerDescription' => $payment->provider_description,
                'amount'              => $round($payment->amount),
                'offline'             => (bool) $payment->offline,
                'action'              => $payment->action,
                'isDeclined'          => (bool) $payment->is_declined,
                'declinedMessage'     => $payment->declined_message,
                'transactionId'       => $payment->transaction_id,
            ])->values()->all(),
        ];
    }

    // =====================================================================
    // Internals
    // =====================================================================

    /**
     * Refundable state of the order, with exact (BigDecimal) amounts.
     */
    public function state(Order $order): array
    {
        $order->loadMissing('items.product', 'billingInformation', 'payment');
        $refunds = $order->refunds()->with('items', 'payments')->get();
        $decimals = $this->precision->decimals($order->store_id, $order->currency_code);

        $refundedQuantities = [];
        $refundedShipping = BigDecimal::zero();
        $refundedHandling = BigDecimal::zero();
        $refunded = BigDecimal::zero();
        $stripeRefunded = BigDecimal::zero();
        $stripeVoided = false;

        foreach ($refunds as $refund) {
            $refunded = $refunded->plus($this->dec($refund->total_amount));
            foreach ($refund->items as $item) {
                if ($item->item_type === OrderRefundItem::TYPE_PRODUCT && $item->order_item_id) {
                    $refundedQuantities[$item->order_item_id] = ($refundedQuantities[$item->order_item_id] ?? 0) + (int) $item->quantity;
                } elseif ($item->item_type === OrderRefundItem::TYPE_SHIPPING) {
                    $refundedShipping = $refundedShipping->plus($this->dec($item->amount));
                } elseif ($item->item_type === OrderRefundItem::TYPE_HANDLING) {
                    $refundedHandling = $refundedHandling->plus($this->dec($item->amount));
                }
            }
            foreach ($refund->payments as $payment) {
                if ($payment->provider_id === OrderRefundPayment::PROVIDER_STRIPE && !$payment->offline) {
                    if ($payment->action === 'void') {
                        $stripeVoided = true;
                    } else {
                        $stripeRefunded = $stripeRefunded->plus($this->dec($payment->amount));
                    }
                }
            }
        }

        $lines = [];
        foreach ($order->items as $item) {
            $ordered = (int) $item->quantity;
            $refundedQty = min($ordered, (int) ($refundedQuantities[$item->id] ?? 0));
            $lines[$item->id] = [
                'orderItemId'        => (int) $item->id,
                'productId'          => $item->product_id ? (int) $item->product_id : null,
                'name'               => $item->displayName() ?: null,
                'sku'                => $item->displaySku(),
                'quantityOrdered'    => $ordered,
                'quantityRefunded'   => $refundedQty,
                'quantityRefundable' => max(0, $ordered - $refundedQty),
                'unitPrice'          => $this->dec($item->price),
            ];
        }

        $charges = OrderShippingCharges::for($order);
        $shippingTotal = $this->dec($charges['shippingCharge'] ?? $order->shipping_cost);
        $handlingTotal = $this->dec($charges['handlingFee'] ?? 0);

        // What the customer's store credit paid is refundable too (BigCommerce
        // splits a full refund into the payment and the store credit).
        $totalPaid = $this->dec($order->total_amount)->plus($this->dec(\App\Services\Checkout\StoreCredit::usedBy($order)));
        // An order refunded in full by the earlier whole-order refund has no
        // refund records: nothing is left to refund on it.
        $legacyRefunded = $refunds->isEmpty() && $order->status === self::STATUS_REFUNDED;
        $available = $legacyRefunded ? BigDecimal::zero() : $this->max0($totalPaid->minus($refunded));

        $payment = $order->payment;
        $isStripe = $payment && $this->isStripePayment($payment);
        $captured = $isStripe && in_array($payment->payment_status, self::CAPTURED_PAYMENT_STATUSES, true);
        $authorized = $isStripe && $payment->payment_status === 'authorized' && !$stripeVoided;
        $stripeRefundable = $captured
            ? $this->max0($this->dec($payment->amount ?? $order->total_amount)->minus($stripeRefunded))
            : BigDecimal::zero();

        $state = [
            'order'              => $order,
            'decimals'           => $decimals,
            'lines'              => $lines,
            'shipping'           => [
                'total'      => $shippingTotal,
                'refunded'   => $refundedShipping,
                'refundable' => $this->max0($shippingTotal->minus($refundedShipping)),
            ],
            'handling'           => [
                'total'      => $handlingTotal,
                'refunded'   => $refundedHandling,
                'refundable' => $this->max0($handlingTotal->minus($refundedHandling)),
            ],
            'totalPaid'          => $totalPaid,
            'storeCreditPaid'    => $this->dec(\App\Services\Checkout\StoreCredit::usedBy($order)),
            'refunded'           => $legacyRefunded ? $totalPaid : $refunded,
            'availableFunds'     => $available,
            'refundCount'        => $refunds->count(),
            'payment'            => $payment,
            'isStripe'           => $isStripe,
            'captured'           => $captured,
            'authorized'         => $authorized,
            'stripeRefundable'   => $stripeRefundable,
            'paymentProvider'    => $isStripe ? 'Credit Card (via Stripe)' : ($this->offlineMethodName($order, $payment) ?? 'Offline / other'),
            'paymentDescription' => $payment?->description,
            'offlineMethod'      => $isStripe ? null : $this->offlineMethodName($order, $payment),
            'blockedReason'      => null,
        ];
        $state['blockedReason'] = $this->blockedReason($order, $state);

        return $state;
    }

    private function blockedReason(Order $order, array $state): ?string
    {
        if ($order->is_draft) {
            return 'Draft orders cannot be refunded.';
        }
        if (in_array($order->status, self::CLOSED_STATUSES, true)) {
            return 'A ' . strtolower((string) $order->status) . ' order cannot be refunded.';
        }
        if (in_array($order->status, self::UNPAID_STATUSES, true) && !$state['captured'] && !$state['authorized']) {
            return 'The order has not been paid yet.';
        }
        if ($this->isZero($state['availableFunds'], $state)) {
            return 'Nothing is left to refund on this order.';
        }

        return null;
    }

    /**
     * Turn a quote/refund request into priced lines and totals.
     *
     * Input (camelCase): items[] {itemType, itemId, quantity, amount},
     * allRemaining, merchantCalculatedOverride {totalAmount}.
     */
    private function buildQuote(array $state, array $input): array
    {
        if ($state['blockedReason'] !== null) {
            throw ValidationException::withMessages(['order' => [$state['blockedReason']]]);
        }

        $requested = [];
        if (!empty($input['allRemaining'])) {
            foreach ($state['lines'] as $line) {
                if ($line['quantityRefundable'] > 0) {
                    $requested[] = ['itemType' => OrderRefundItem::TYPE_PRODUCT, 'itemId' => $line['orderItemId'], 'quantity' => $line['quantityRefundable']];
                }
            }
            if ($state['shipping']['refundable']->isPositive()) {
                $requested[] = ['itemType' => OrderRefundItem::TYPE_SHIPPING, 'amount' => (string) $state['shipping']['refundable']];
            }
            if ($state['handling']['refundable']->isPositive()) {
                $requested[] = ['itemType' => OrderRefundItem::TYPE_HANDLING, 'amount' => (string) $state['handling']['refundable']];
            }
            // Funds not tied to a line (e.g. a fee): refund what is left.
            if ($requested === []) {
                $requested[] = ['itemType' => OrderRefundItem::TYPE_ORDER, 'amount' => (string) $state['availableFunds']];
            }
        } else {
            $requested = array_values($input['items'] ?? []);
        }

        $lines = [];
        $usedQuantities = [];
        $shipping = BigDecimal::zero();
        $handling = BigDecimal::zero();
        $subtotal = BigDecimal::zero();

        foreach ($requested as $index => $item) {
            $type = strtoupper((string) ($item['itemType'] ?? ''));
            $key = "items.$index";

            if ($type === OrderRefundItem::TYPE_PRODUCT) {
                $itemId = (int) ($item['itemId'] ?? 0);
                $line = $state['lines'][$itemId] ?? null;
                if (!$line) {
                    throw ValidationException::withMessages(["$key.itemId" => ['The item is not part of this order.']]);
                }
                $quantity = (int) ($item['quantity'] ?? 0);
                if ($quantity < 1) {
                    continue; // quantity 0: nothing chosen on this line
                }
                $usedQuantities[$itemId] = ($usedQuantities[$itemId] ?? 0) + $quantity;
                if ($usedQuantities[$itemId] > $line['quantityRefundable']) {
                    throw ValidationException::withMessages(["$key.quantity" => [
                        'Only ' . $line['quantityRefundable'] . ' of this item can still be refunded.',
                    ]]);
                }
                $amount = $line['unitPrice']->multipliedBy($quantity)->toScale($state['decimals'], RoundingMode::HALF_UP);
                $lines[] = [
                    'itemType'    => $type,
                    'orderItemId' => $itemId,
                    'productId'   => $line['productId'],
                    'name'        => $line['name'],
                    'quantity'    => $quantity,
                    'unitPrice'   => $line['unitPrice'],
                    'amount'      => $amount,
                ];
                $subtotal = $subtotal->plus($amount);
                continue;
            }

            if (!in_array($type, [OrderRefundItem::TYPE_SHIPPING, OrderRefundItem::TYPE_HANDLING, OrderRefundItem::TYPE_ORDER], true)) {
                throw ValidationException::withMessages(["$key.itemType" => ['Use PRODUCT, SHIPPING, HANDLING or ORDER.']]);
            }
            if (!is_numeric($item['amount'] ?? null) || $this->dec($item['amount'])->isNegative()) {
                throw ValidationException::withMessages(["$key.amount" => ['Enter an amount of 0 or more.']]);
            }
            $amount = $this->dec($item['amount'])->toScale($state['decimals'], RoundingMode::HALF_UP);
            if ($amount->isZero()) {
                continue;
            }

            if ($type === OrderRefundItem::TYPE_SHIPPING) {
                $shipping = $shipping->plus($amount);
                if ($shipping->isGreaterThan($state['shipping']['refundable']->toScale($state['decimals'], RoundingMode::HALF_UP))) {
                    throw ValidationException::withMessages(["$key.amount" => [
                        'Shipping refund cannot exceed ' . $this->label($state['shipping']['refundable'], $state) . '.',
                    ]]);
                }
            } elseif ($type === OrderRefundItem::TYPE_HANDLING) {
                $handling = $handling->plus($amount);
                if ($handling->isGreaterThan($state['handling']['refundable']->toScale($state['decimals'], RoundingMode::HALF_UP))) {
                    throw ValidationException::withMessages(["$key.amount" => [
                        'Handling refund cannot exceed ' . $this->label($state['handling']['refundable'], $state) . '.',
                    ]]);
                }
            } elseif ($amount->isGreaterThan($state['availableFunds']->toScale($state['decimals'], RoundingMode::HALF_UP))) {
                throw ValidationException::withMessages(["$key.amount" => [
                    'Order level refund cannot exceed the funds available (' . $this->label($state['availableFunds'], $state) . ').',
                ]]);
            }

            $lines[] = [
                'itemType'    => $type,
                'orderItemId' => null,
                'productId'   => null,
                'name'        => $this->itemTypeLabel($type),
                'quantity'    => null,
                'unitPrice'   => null,
                'amount'      => $amount,
            ];
            $subtotal = $subtotal->plus($amount);
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['items' => ['Choose at least one item, shipping, handling or an order level amount to refund.']]);
        }

        $available = $state['availableFunds']->toScale($state['decimals'], RoundingMode::HALF_UP);
        $override = $input['merchantCalculatedOverride']['totalAmount'] ?? null;
        $usesOverride = $override !== null && $override !== '';
        $adjustment = BigDecimal::zero();

        if ($usesOverride) {
            if (!is_numeric($override) || $this->dec($override)->isNegative()) {
                throw ValidationException::withMessages(['merchantCalculatedOverride.totalAmount' => ['Enter an amount of 0 or more.']]);
            }
            $total = $this->dec($override)->toScale($state['decimals'], RoundingMode::HALF_UP);
            if ($total->isGreaterThan($available)) {
                throw ValidationException::withMessages(['merchantCalculatedOverride.totalAmount' => [
                    'The refund cannot exceed the funds available (' . $this->label($available, $state) . ').',
                ]]);
            }
        } else {
            $total = $subtotal;
            // Discounts make the lines worth more than what was paid: cap at
            // the funds available (BigCommerce "adjustment", negative).
            if ($total->isGreaterThan($available)) {
                $adjustment = $available->minus($total);
                $total = $available;
            }
        }

        // What a payment provider can pay back (e.g. 3-decimal store
        // prices, 2-decimal card currency): BigCommerce "rounding".
        $payable = BigDecimal::of($this->converter->fromMinorUnits(
            $this->converter->toMinorUnits((string) $total, (string) $state['order']->currency_code),
            (string) $state['order']->currency_code
        ))->toScale(max($state['decimals'], 0), RoundingMode::HALF_UP);
        $rounding = $payable->minus($total);
        $total = $payable;

        if (!$total->isPositive()) {
            throw ValidationException::withMessages(['items' => ['The refund total must be greater than zero.']]);
        }

        return [
            'lines'                => $lines,
            'subtotal'             => $subtotal,
            'adjustment'           => $adjustment,
            'rounding'             => $rounding,
            'total'                => $total,
            'usesMerchantOverride' => $usesOverride,
            'methods'              => $this->methods($state, $total, !empty($input['returnRequestId'])),
        ];
    }

    /**
     * The ways the refund can be paid back (BigCommerce refund_methods).
     */
    private function methods(array $state, BigDecimal $total, bool $forReturn = false): array
    {
        $order = $state['order'];
        $methods = [];

        if ($state['isStripe']) {
            $method = [
                'providerId'                => OrderRefundPayment::PROVIDER_STRIPE,
                'providerDescription'       => 'Credit Card (via Stripe)',
                'amount'                    => $total,
                'offline'                   => false,
                'offlineProvider'           => false,
                'action'                    => 'refund',
                'isAvailable'               => true,
                'unavailableReason'         => null,
                // "Refund transaction processed external to BigCommerce".
                'canMarkProcessedExternally' => true,
                'description'               => 'Funds will be returned via this payment provider.',
            ];

            if ($state['authorized']) {
                // Not captured: only the whole authorization can be released.
                $whole = $state['refunded']->isZero() && $total->isGreaterThanOrEqualTo(
                    $state['availableFunds']->toScale($state['decimals'], RoundingMode::HALF_UP)
                );
                $method['action'] = 'void';
                $method['description'] = 'The payment was authorized but not captured: the authorization will be voided.';
                // An order paid partly with store credit: the void covers the
                // card part, the store credit part goes back as store credit.
                if ($state['storeCreditPaid']->isPositive()) {
                    $method['amount'] = $this->max0($total->minus(BigDecimal::min($total, $state['storeCreditPaid'])));
                    $method['voidAmount'] = $method['amount'];
                }
                if (!$whole) {
                    $method['isAvailable'] = false;
                    $method['unavailableReason'] = 'The payment has not been captured. Capture it before a partial refund, or refund the whole order to void the authorization.';
                }
            } elseif (!$state['captured'] || !$state['stripeRefundable']->isPositive()) {
                $method['isAvailable'] = false;
                $method['amount'] = BigDecimal::zero();
                $method['unavailableReason'] = 'Nothing is left to refund on the Stripe payment.';
            } elseif ($total->isGreaterThan($state['stripeRefundable'])) {
                $method['amount'] = $state['stripeRefundable'];
            }

            $methods[] = $method;
        }

        // The order's own offline method (BigCommerce lists e.g. "Bank
        // deposit" with "Refund transaction processed external").
        if (!$state['isStripe'] && $state['offlineMethod']) {
            $methods[] = [
                'providerId'                 => OrderRefundPayment::PROVIDER_OFFLINE,
                'providerDescription'        => $state['offlineMethod'],
                'amount'                     => $total,
                'offline'                    => true,
                'offlineProvider'            => true,
                'action'                     => 'refund',
                'isAvailable'                => true,
                'unavailableReason'          => null,
                'canMarkProcessedExternally' => false,
                'description'                => 'Refund transaction processed external to the platform: return the money with ' . $state['offlineMethod'] . '.',
            ];
        }

        $customer = $order->customer_id ? Customer::find($order->customer_id) : null;
        // Settings > Returns "Allow Store Credits?": whether staff may issue
        // store credit for returned items.
        $creditsForReturnsOff = $forReturn
            && !app(OrderReturnService::class)->settings((int) $order->store_id)['allowStoreCredits'];
        // Authorized card + store credit: the store credit part can go back
        // while the card authorization is voided.
        $creditBackWhileAuthorized = $state['authorized'] && $state['storeCreditPaid']->isPositive();
        $methods[] = [
            'providerId'                 => OrderRefundPayment::PROVIDER_STORE_CREDIT,
            'providerDescription'        => 'Store Credit',
            'amount'                     => $creditBackWhileAuthorized ? BigDecimal::min($total, $state['storeCreditPaid']) : $total,
            'offline'                    => false,
            'offlineProvider'            => false,
            'action'                     => 'refund',
            'isAvailable'                => (bool) $customer && (!$state['authorized'] || $creditBackWhileAuthorized) && !$creditsForReturnsOff,
            'unavailableReason'          => !$customer
                ? 'Unable to provide store credit for a guest customer.'
                : (($state['authorized'] && !$creditBackWhileAuthorized) ? 'Capture the payment before refunding it as store credit.'
                    : ($creditsForReturnsOff ? 'Store credits for returned items are turned off in Settings > Returns.' : null)),
            'canMarkProcessedExternally' => false,
            'description'                => "This amount will be credited to customer's account.",
        ];

        $methods[] = [
            'providerId'                 => OrderRefundPayment::PROVIDER_CUSTOM,
            'providerDescription'        => 'Refund customer through third party provider',
            'amount'                     => $total,
            'offline'                    => true,
            'offlineProvider'            => true,
            'action'                     => 'refund',
            'isAvailable'                => !$state['authorized'],
            'unavailableReason'          => $state['authorized'] ? 'Capture the payment before refunding it outside the platform.' : null,
            'canMarkProcessedExternally' => false,
            'description'                => 'Refund processed external to the platform.',
        ];

        return $methods;
    }

    /**
     * Check the chosen payments against the quote: known, available
     * methods, amounts adding up to the refund total.
     */
    private function validatePayments(Order $order, array $state, array $quote, mixed $payments): array
    {
        if (!is_array($payments) || $payments === []) {
            throw ValidationException::withMessages(['payments' => ['Choose how the refund is paid back.']]);
        }

        $methods = collect($quote['methods'])->keyBy('providerId');
        $sum = BigDecimal::zero();
        $result = [];
        $seen = [];

        foreach (array_values($payments) as $index => $payment) {
            $key = "payments.$index";
            $providerId = (string) ($payment['providerId'] ?? '');
            $method = $methods->get($providerId);
            if (!$method) {
                throw ValidationException::withMessages(["$key.providerId" => ['Use one of: ' . $methods->keys()->implode(', ') . '.']]);
            }
            if (isset($seen[$providerId])) {
                throw ValidationException::withMessages(["$key.providerId" => ['Each refund method can be used once per refund.']]);
            }
            $seen[$providerId] = true;

            $offline = in_array($providerId, [OrderRefundPayment::PROVIDER_CUSTOM, OrderRefundPayment::PROVIDER_OFFLINE], true)
                ? true
                : (bool) ($payment['offline'] ?? false);
            $externallyProcessed = $providerId === OrderRefundPayment::PROVIDER_STRIPE && $offline;

            if (!$method['isAvailable'] && !($externallyProcessed && $state['captured'])) {
                throw ValidationException::withMessages(["$key.providerId" => [$method['unavailableReason'] ?? 'This refund method is not available.']]);
            }
            if ($externallyProcessed && $method['action'] === 'void') {
                throw ValidationException::withMessages(["$key.offline" => ['An authorization that was never captured cannot be marked as refunded externally.']]);
            }

            if (!is_numeric($payment['amount'] ?? null)) {
                throw ValidationException::withMessages(["$key.amount" => ['Enter the amount refunded with this method.']]);
            }
            $amount = $this->dec($payment['amount'])->toScale($state['decimals'], RoundingMode::HALF_UP);
            if (!$amount->isPositive()) {
                throw ValidationException::withMessages(["$key.amount" => ['The amount must be greater than zero.']]);
            }
            $limit = $externallyProcessed ? $quote['total'] : $method['amount'];
            if ($amount->isGreaterThan($limit->toScale($state['decimals'], RoundingMode::HALF_UP))) {
                throw ValidationException::withMessages(["$key.amount" => [
                    'At most ' . $this->label($limit, $state) . ' can be refunded with ' . $method['providerDescription'] . '.',
                ]]);
            }
            if ($method['action'] === 'void' && !$amount->isEqualTo(($method['voidAmount'] ?? $quote['total'])->toScale($state['decimals'], RoundingMode::HALF_UP))) {
                throw ValidationException::withMessages(["$key.amount" => ['A void releases the whole authorization: use the full refund total.']]);
            }

            $sum = $sum->plus($amount);
            $result[] = [
                'providerId'          => $providerId,
                'providerDescription' => $method['providerDescription'],
                'amount'              => $amount,
                'offline'             => $offline,
                'action'              => $externallyProcessed ? 'refund' : $method['action'],
            ];
        }

        if (!$sum->isEqualTo($quote['total'])) {
            throw ValidationException::withMessages(['payments' => [
                'The refund methods add up to ' . $this->label($sum, $state)
                    . ' but the refund total is ' . $this->label($quote['total'], $state) . '.',
            ]]);
        }

        return $result;
    }

    private function presentQuote(Order $order, array $state, array $quote): array
    {
        return [
            'orderId'                  => $order->public_id,
            'currencyCode'             => $order->currency_code,
            'currencySymbol'           => $order->currency_symbol,
            'items'                    => array_map(fn ($line) => [
                'itemType'  => $line['itemType'],
                'itemId'    => $line['orderItemId'],
                'productId' => $line['productId'],
                'name'      => $line['name'],
                'quantity'  => $line['quantity'],
                'unitPrice' => $line['unitPrice'] ? $this->out($line['unitPrice'], $state) : null,
                'amount'    => $this->out($line['amount'], $state),
            ], $quote['lines']),
            'subtotal'                 => $this->out($quote['subtotal'], $state),
            'totalRefundTaxAmount'     => 0.0,
            'adjustment'               => $this->out($quote['adjustment'], $state),
            'rounding'                 => $this->out($quote['rounding'], $state),
            'totalRefundAmount'        => $this->out($quote['total'], $state),
            'availableFunds'           => $this->out($state['availableFunds'], $state),
            'usesMerchantOverride'     => $quote['usesMerchantOverride'],
            'taxInclusive'             => false,
            'refundMethods'            => array_map(fn ($method) => [
                'providerId'                 => $method['providerId'],
                'providerDescription'        => $method['providerDescription'],
                'description'                => $method['description'],
                'amount'                     => $this->out($method['amount'], $state),
                'offline'                    => $method['offline'],
                'offlineProvider'            => $method['offlineProvider'],
                'action'                     => $method['action'],
                'isAvailable'                => $method['isAvailable'],
                'unavailableReason'          => $method['unavailableReason'],
                'canMarkProcessedExternally' => $method['canMarkProcessedExternally'],
            ], $quote['methods']),
            'returnToStockDefault'     => $this->restockDefault((int) $order->store_id),
        ];
    }

    private function resolveReturnRequest(Order $order, mixed $id): ?ReturnRequest
    {
        if ($id === null || $id === '') {
            return null;
        }
        $returnRequest = ReturnRequest::query()
            ->whereKey((int) $id)
            ->where('store_id', $order->store_id)
            ->where('order_id', $order->id)
            ->first();
        if (!$returnRequest) {
            throw ValidationException::withMessages(['returnRequestId' => ['The return request does not belong to this order.']]);
        }

        return $returnRequest;
    }

    private function updatePaymentStatus(Payment $payment, array $state, array $payments): void
    {
        foreach ($payments as $refundPayment) {
            if ($refundPayment['providerId'] !== OrderRefundPayment::PROVIDER_STRIPE || $refundPayment['offline']) {
                continue;
            }
            if ($refundPayment['action'] === 'void') {
                $payment->update(['payment_status' => 'cancelled']);

                return;
            }
            $left = $state['stripeRefundable']->minus($refundPayment['amount']);
            $payment->update(['payment_status' => $this->isZero($left, $state) ? 'refunded' : 'partially_refunded']);

            return;
        }
    }

    /** Put refunded units back in stock, the line's units on backorder first. */
    private function restock(Order $order, array $line): bool
    {
        $backordered = 0;
        if ($line['orderItemId'] && \App\Services\StockPolicy::ready()) {
            $returnedBefore = (int) OrderRefundItem::query()
                ->where('order_id', $order->id)
                ->where('order_item_id', $line['orderItemId'])
                ->where('returned_to_stock', true)
                ->sum('quantity');
            $backordered = max(0, (int) \App\Models\OrderItem::query()->whereKey($line['orderItemId'])->value('quantity_backordered') - $returnedBefore);
        }

        return app(\App\Services\InventoryStock::class)
            ->giveBack((int) $order->store_id, (int) $line['productId'], (int) $line['quantity'], $backordered);
    }

    /**
     * Store credit is kept in the store's default currency: convert the
     * order-currency amount with the order's exchange-rate snapshot.
     */
    private function addStoreCredit(Order $order, BigDecimal $amount): void
    {
        $rate = $this->dec($order->exchange_rate);
        $credit = $rate->isPositive() ? $amount->dividedBy($rate, 2, RoundingMode::HALF_UP) : $amount->toScale(2, RoundingMode::HALF_UP);

        Customer::query()
            ->whereKey($order->customer_id)
            ->where('store_id', $order->store_id)
            ->update(['store_credit' => DB::raw('COALESCE(store_credit, 0) + ' . (string) $credit)]);

        // Store credit history (after the checkout store credit migration).
        app(\App\Services\Checkout\StoreCredit::class)->recordRefund($order, (float) (string) $credit, (float) (string) $amount);
    }

    /** Settings > Inventory "adjust stock on refund / cancel" (off without a saved setting). */
    private function restockDefault(int $storeId): bool
    {
        try {
            return (bool) optional(
                \App\Models\InventorySetting::query()->where('store_id', $storeId)->first()
            )->auto_adjust_stock_on_refund_cancel;
        } catch (\Throwable) {
            return false;
        }
    }

    private function recordHistory(Order $order, OrderRefund $refund, array $quote, array $payments, array $state, ?array $statusChange, bool $restocked): void
    {
        $amount = ($order->currency_symbol ?: '') . $this->precision->number((string) $quote['total'], $order->store_id, $order->currency_code);
        $methods = implode(', ', array_map(
            fn ($p) => $p['providerDescription'] . ($p['providerId'] === OrderRefundPayment::PROVIDER_STRIPE && $p['offline'] ? ' (processed externally)' : '')
                . ' ' . $this->label($p['amount'], $state),
            $payments
        ));

        try {
            if ($statusChange) {
                OrderTimeline::addEvent($order->id, $order->store_id, 'status_changed', 'Order status changed', [
                    'previous_status' => $statusChange[0],
                    'new_status'      => $statusChange[1],
                ], 'dot');
            }
            OrderTimeline::addEvent(
                $order->id,
                $order->store_id,
                $order->status === self::STATUS_REFUNDED ? 'order_refunded' : 'order_partially_refunded',
                'Refund of ' . $amount . ' issued for order #' . $order->order_number,
                array_filter([
                    'refund_id'         => $refund->id,
                    'amount'            => $amount,
                    'refunded_by'       => $this->staffEmail($refund->user_id),
                    'refund_type'       => $this->refundTypeLabel($quote['lines']),
                    'methods'           => $methods,
                    'reason'            => $refund->reason,
                    'returned_to_stock' => $restocked ? 'yes' : 'no',
                    'return_request_id' => $refund->return_request_id,
                ], fn ($value) => $value !== null && $value !== ''),
                'payment'
            );
        } catch (\Throwable $e) {
            Log::warning('Unable to record refund timeline.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        try {
            \App\Services\StoreLogService::staffOrderAction(
                $order,
                'Order #' . \App\Services\StoreLogService::orderNumber($order) . ' refunded ' . $amount
                    . ' | Methods: ' . $methods
                    . ($statusChange ? ' | Status changed from "' . $statusChange[0] . '" to "' . $statusChange[1] . '"' : ''),
                'order_refund',
                ['status' => $statusChange[0] ?? $order->status],
                ['status' => $order->status, 'refund_id' => $refund->id, 'refund_amount' => (string) $quote['total']]
            );
        } catch (\Throwable $e) {
            Log::warning('Unable to record refund staff log.', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function staffEmail(?int $userId): ?string
    {
        if (!$userId) {
            return null;
        }
        try {
            return (new \App\Models\User())->setConnection('central')->newQuery()->whereKey($userId)->value('email');
        } catch (\Throwable) {
            return null;
        }
    }

    /** "This was an order level refund" / item refund, as on BigCommerce's timeline. */
    private function refundTypeLabel(array $lines): string
    {
        $types = array_unique(array_column($lines, 'itemType'));

        return $types === [OrderRefundItem::TYPE_ORDER] ? 'This was an order level refund' : 'Refund of items';
    }

    /** Customer details and refund rate (last 365 days), as on BigCommerce's refund page. */
    private function customerDetails(Order $order): array
    {
        // orders.billing_address is the billing address; billing_information
        // holds the shipping one.
        $billing = \App\Http\Resources\OrderResource::billingAddressOf($order);
        $email = $order->billingInformation?->email ?: ($billing['email'] ?? null);
        $since = now()->subDays(365);

        $orders = Order::query()
            ->where('store_id', $order->store_id)
            ->where('is_draft', 0)
            ->where('created_at', '>=', $since)
            ->when(
                $order->customer_id,
                fn ($q) => $q->where('customer_id', $order->customer_id),
                fn ($q) => $email
                    ? $q->whereHas('billingInformation', fn ($b) => $b->where('email', $email))
                    : $q->whereKey($order->id)
            );
        $total = (clone $orders)->count();
        $refunded = (clone $orders)->whereIn('status', [self::STATUS_REFUNDED, self::STATUS_PARTIALLY_REFUNDED])->count();

        return [
            'customerId'     => $order->customer_id,
            'isGuest'        => !$order->customer_id,
            'name'           => ($billing['name'] ?? null) ?: $order->name,
            'email'          => $email,
            'billingAddress' => $billing ? [
                'firstName'    => $billing['firstName'],
                'lastName'     => $billing['lastName'],
                'companyName'  => $billing['companyName'],
                'addressLine1' => $billing['addressLine1'],
                'addressLine2' => $billing['addressLine2'],
                'city'         => $billing['city'],
                'state'        => $billing['state'],
                'zip'          => $billing['zip'],
                'country'      => $billing['country'],
            ] : null,
            'refundRate'     => [
                'orders'   => $total,
                'refunded' => $refunded,
                'percent'  => $total > 0 ? round($refunded * 100 / $total, 2) : 0.0,
            ],
        ];
    }

    /** "Order source" as BigCommerce prints it: "Manual" for dashboard orders, "Storefront" for the shop's. */
    private function orderSourceLabel(Order $order): string
    {
        $channel = trim((string) $order->channel);

        return match ($channel) {
            'admin-panel' => 'Manual',
            '', 'storefront', 'preorder' => 'Storefront',
            default => $channel,
        };
    }

    /** Name of a non-gateway payment ("Bank deposit", "Cash on delivery", "Manual payment"), or null. */
    private function offlineMethodName(Order $order, ?Payment $payment): ?string
    {
        if ($payment && $payment->payment_method) {
            return $payment->payment_method === 'manual_payment'
                ? 'Manual payment'
                : ucfirst(str_replace('_', ' ', (string) $payment->payment_method));
        }
        $name = trim((string) ($order->billingInformation?->payment_method ?? ''));
        if ($name === '' || strcasecmp($name, 'draft') === 0 || stripos($name, 'stripe') !== false) {
            return null;
        }

        return $name;
    }

    private function isStripePayment(Payment $payment): bool
    {
        return !empty($payment->stripe_session_id) && empty($payment->payment_method);
    }

    private function itemTypeLabel(string $type): string
    {
        return match ($type) {
            OrderRefundItem::TYPE_SHIPPING => 'Shipping cost',
            OrderRefundItem::TYPE_HANDLING => 'Handling fee',
            OrderRefundItem::TYPE_ORDER    => 'Order level refund',
            default                        => 'Item',
        };
    }

    /** Below the smallest unit of the order currency counts as nothing left. */
    private function isZero(BigDecimal $amount, array $state): bool
    {
        return $amount->toScale($state['decimals'], RoundingMode::HALF_UP)->isLessThanOrEqualTo(0)
            || $this->converter->toMinorUnits((string) $this->max0($amount), (string) $state['order']->currency_code) === 0;
    }

    private function out(BigDecimal $amount, array $state): float
    {
        return $amount->toScale($state['decimals'], RoundingMode::HALF_UP)->toFloat();
    }

    private function label(BigDecimal $amount, array $state): string
    {
        $order = $state['order'];

        return ($order->currency_symbol ?: '') . $this->precision->number((string) $amount, $order->store_id, $order->currency_code);
    }

    private function max0(BigDecimal $amount): BigDecimal
    {
        return $amount->isNegative() ? BigDecimal::zero() : $amount;
    }

    private function dec(mixed $value): BigDecimal
    {
        return BigDecimal::of($this->num($value));
    }

    private function num(mixed $value): string
    {
        if ($value instanceof BigDecimal) {
            return (string) $value;
        }
        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') ?: '0';
        }

        return is_numeric($value) ? trim((string) $value) : '0';
    }
}
