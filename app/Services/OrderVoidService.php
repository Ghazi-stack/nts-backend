<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderTimeline;
use App\Models\Payment;
use App\Services\Refunds\StripeRefundGateway;
use App\Support\OrderPaymentState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * BigCommerce "Void Transaction": releases a card authorization that was
 * never captured, marks the payment void and cancels the order.
 */
class OrderVoidService
{
    public function __construct(private StripeRefundGateway $gateway)
    {
    }

    /** @throws RuntimeException when there is nothing to void, or Stripe refuses */
    public function void(Order $order): Order
    {
        return DB::connection('tenant')->transaction(function () use ($order) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->where('order_id', $locked->id)->lockForUpdate()->first();
            $locked->setRelation('payment', $payment);

            if (!OrderPaymentState::isOpenAuthorization($locked)) {
                throw new RuntimeException($payment
                    ? 'This payment cannot be voided. Current status: ' . OrderPaymentState::label($payment->payment_status) . '.'
                    : 'Only card payments that are authorized and not captured can be voided.');
            }

            $previousStatus = $locked->status;

            // Last step that can fail: a Stripe refusal leaves everything as it was.
            try {
                $this->gateway->void($payment, 'nts_void_s' . $locked->store_id . '_o' . $locked->id);
            } catch (\Throwable $e) {
                // Already released in Stripe (voided there, or expired): only
                // the order here is behind, so bring it up to date.
                if (!str_contains($e->getMessage(), 'Stripe status: canceled')) {
                    Log::warning('Void refused by Stripe.', ['store_id' => $locked->store_id, 'order_id' => $locked->id, 'error' => $e->getMessage()]);
                    throw new RuntimeException('The transaction could not be voided: ' . $e->getMessage(), 0, $e);
                }
            }

            $payment->update(['payment_status' => 'cancelled']);
            $locked->status = 'Cancelled';
            $locked->save(); // the status observer sends the customer email

            $amount = ($locked->currency_symbol ?: '') . app(CurrencyPrecision::class)
                ->number((string) $payment->amount, $locked->store_id, $locked->currency_code);
            OrderTimeline::addEvent($locked->id, $locked->store_id, 'payment_voided', 'Payment of ' . $amount . ' voided for order #' . $locked->order_number, [
                'source'         => 'Credit Card (via Stripe)',
                'payment_intent' => $payment->stripe_session_id,
                'amount'         => $amount,
            ], 'payment');
            if ($previousStatus !== 'Cancelled') {
                OrderTimeline::addEvent($locked->id, $locked->store_id, 'status_changed', 'Order status changed', [
                    'previous_status' => $previousStatus,
                    'new_status'      => 'Cancelled',
                ], 'dot');
                app(OrderStockReturn::class)->onCancelled($locked);
                // Stores without saved Order notification settings: the
                // status email the dashboard's status change sends.
                DB::connection('tenant')->afterCommit(fn () => app(OrderStatusNotificationService::class)->sendLegacyStatusEmail($locked, $previousStatus));
            }

            StoreLogService::staffOrderAction(
                $locked,
                'Transaction voided for order #' . StoreLogService::orderNumber($locked) . ' | Amount: ' . $amount,
                'order_void',
                ['status' => $previousStatus],
                ['status' => 'Cancelled']
            );

            return $locked;
        });
    }
}
