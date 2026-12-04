<?php

namespace App\Services;

use App\Models\OrderTimeline;
use App\Models\Payment;
use Illuminate\Support\Facades\Log;

/**
 * Applies a charge.refunded event (refund made in the Stripe dashboard or via
 * the API) to the local payment and order. Shared by the platform and
 * Connect webhooks so both behave identically.
 */
class StripeRefundWebhookRecorder
{
    public function record(Payment $payment, object $charge, int $storeId): void
    {
        $order = $payment->order;
        $fullyRefunded = (bool) ($charge->refunded ?? false);
        $refunded = (int) ($charge->amount_refunded ?? 0);
        $currency = strtoupper((string) ($charge->currency ?? ($payment->stripe_currency ?? '')));
        // "GBP 12.50": the refunded amount at the store's precision for the currency.
        $amountLabel = $currency . ' ' . app(\App\Services\CurrencyPrecision::class)->number(
            app(\App\Services\CurrencyConverter::class)->fromMinorUnits($refunded, $currency),
            $storeId,
            $currency
        );

        if ($fullyRefunded) {
            if ($payment->payment_status === 'refunded') {
                return;
            }

            $payment->update(['payment_status' => 'refunded']);
            if ($order && $order->status !== 'Refunded') {
                $previousStatus = $order->status;
                $order->update(['status' => 'Refunded']);
                $this->timeline($order->id, $storeId, 'status_changed', 'Order status changed', [
                    'previous_status' => $previousStatus,
                    'new_status' => 'Refunded',
                ], 'dot');
            }
            if ($order) {
                $this->timeline($order->id, $storeId, 'payment_refunded', 'Payment refunded in Stripe.', [
                    'source' => 'Stripe',
                    'charge' => $charge->id ?? null,
                    'amount' => $amountLabel,
                ], 'payment');
            }

            return;
        }

        // Partial refund: record it without changing the payment status.
        if ($order && $refunded > 0) {
            $this->timeline($order->id, $storeId, 'payment_partially_refunded', 'Payment partially refunded in Stripe.', [
                'source' => 'Stripe',
                'charge' => $charge->id ?? null,
                'amount_refunded' => $amountLabel,
            ], 'payment');
        }
    }

    private function timeline(int $orderId, int $storeId, string $type, string $title, array $data, string $icon): void
    {
        try {
            OrderTimeline::addEvent($orderId, $storeId, $type, $title, $data, $icon);
        } catch (\Throwable $exception) {
            Log::warning('Unable to record Stripe refund timeline.', [
                'order_id' => $orderId,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
