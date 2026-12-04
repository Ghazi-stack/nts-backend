<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\Log;

/**
 * State rules shared by the platform and Connect Stripe webhooks
 * (ECOMAPI-14). Stripe delivers events out of order and redelivers them;
 * an event must never move a payment or order backwards, e.g. a late
 * payment_intent.succeeded must not reopen a refunded or shipped order.
 */
class StripeWebhookPaymentGuard
{
    /** Payment states no payment_intent.* event may change. */
    public const FINAL_PAYMENT_STATUSES = [
        'completed',
        'refunded',
        'partially_refunded',
        'cancelled',
        'canceled',
    ];

    /** Order states in which the order is still waiting for its payment. */
    public const AWAITING_PAYMENT_ORDER_STATUSES = [
        'Incomplete',
        'Pending',
        'Awaiting Payment',
        'Payment Failed',
        'Payment Expired',
        'Declined',
    ];

    /** Whether payment_intent.succeeded / amount_capturable_updated / payment_failed may update it. */
    public static function paymentIsOpen(Payment $payment): bool
    {
        return !in_array((string) $payment->payment_status, self::FINAL_PAYMENT_STATUSES, true);
    }

    /** Whether a payment event may change the order status. */
    public static function orderAwaitsPayment($order): bool
    {
        if (!$order) {
            return false;
        }

        $status = (string) ($order->status ?? '');

        return $status === '' || in_array($status, self::AWAITING_PAYMENT_ORDER_STATUSES, true);
    }

    /**
     * The intent must be in the currency the payment was taken in. A
     * mismatch is logged and the event is not applied. An amount difference
     * is only logged: multi-address payments currently record the combined
     * amount (ECOMAPI-21) and partial captures are allowed.
     */
    public static function intentMatchesPayment(Payment $payment, object $intent, string $eventId): bool
    {
        $snapshotCurrency = strtolower((string) ($payment->stripe_currency ?? ''));
        $intentCurrency = strtolower((string) ($intent->currency ?? ''));

        if ($snapshotCurrency !== '' && $intentCurrency !== '' && $snapshotCurrency !== $intentCurrency) {
            Log::critical('Stripe webhook currency does not match the payment; event not applied.', [
                'event_id' => $eventId,
                'payment_id' => $payment->id,
            ]);

            return false;
        }

        if ($payment->amount !== null && isset($intent->amount)) {
            // Provider minor units of the recorded amount (cents, yen, ...).
            $expectedCents = app(\App\Services\CurrencyConverter::class)->toMinorUnits((float) $payment->amount, $intentCurrency !== '' ? $intentCurrency : $snapshotCurrency);
            if (abs($expectedCents - (int) $intent->amount) > 1) {
                Log::warning('Stripe webhook intent amount differs from the payment record.', [
                    'event_id' => $eventId,
                    'payment_id' => $payment->id,
                    'expected_cents' => $expectedCents,
                    'intent_cents' => (int) $intent->amount,
                ]);
            }
        }

        return true;
    }

    /**
     * Whether a webhook for an unknown PaymentIntent should be retried by
     * Stripe (the checkout may not have committed its payment row yet).
     * Only events for this store's own recent intents are retried;
     * everything else is acknowledged so Stripe stops redelivering it.
     */
    public static function shouldRetryUnmatched(object $event, object $intent, int $storeId): bool
    {
        if (!in_array((string) ($event->type ?? ''), ['payment_intent.succeeded', 'payment_intent.amount_capturable_updated'], true)) {
            return false;
        }

        $metadataStoreId = (string) ($intent->metadata->store_id ?? '');
        if ($metadataStoreId === '' || $metadataStoreId !== (string) $storeId) {
            return false;
        }

        // Express checkout intents never get a checkout payment row here.
        if ((string) ($intent->metadata->checkout_type ?? '') === 'express_checkout') {
            return false;
        }

        $created = (int) ($event->created ?? 0);

        return $created > 0 && $created >= now()->subHour()->getTimestamp();
    }
}
