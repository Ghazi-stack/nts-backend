<?php

namespace App\Services;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\StripeCheckoutSession;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * checkout.session.* events for storefront Checkout Sessions, from the
 * Connect webhook (connected accounts) or the store's platform webhook
 * (Stripe Connect disabled). The signature, store and environment are
 * verified by the controller; this matches the event to its pending
 * checkout on the same account and acts on it:
 *
 * - completed (paid, or authorized with manual capture) and
 *   async_payment_succeeded: create the order unless it exists;
 * - completed while unpaid (delayed methods): awaiting payment, no order;
 * - async_payment_failed: failed; expired: expired (payload dropped).
 *
 * Order creation is shared with place-order and locks the pending checkout,
 * so the two never create two orders. A server error throws, so Stripe
 * redelivers the event.
 */
class StripeCheckoutSessionWebhook
{
    public const EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ];

    public static function handles(object $event): bool
    {
        return in_array($event->type ?? null, self::EVENTS, true);
    }

    /** @return string what was done (for logs and tests) */
    public function handle(object $event, int $storeId, object $centralStore, ?string $eventAccountId): string
    {
        $session = $event->data->object ?? null;
        $sessionId = is_object($session) ? ($session->id ?? null) : null;
        if (!is_string($sessionId) || !str_starts_with($sessionId, 'cs_')) {
            return 'ignored_no_session';
        }

        $pending = StripeCheckoutSession::where('store_id', $storeId)
            ->where('stripe_session_id', $sessionId)
            ->first();
        if (!$pending) {
            // Not a storefront checkout of this store.
            return 'ignored_unknown_session';
        }

        // Same account (null = platform) and environment the session was
        // created on, and the session's own store binding.
        $metadata = $session->metadata ?? null;
        if ((string) ($pending->stripe_account_id ?? '') !== (string) ($eventAccountId ?? '')
            || (bool) ($event->livemode ?? false) !== (bool) $pending->livemode
            || (string) ($metadata['storeId'] ?? '') !== (string) $storeId) {
            Log::warning('Stripe Checkout Session event does not match its pending checkout.', [
                'event_id' => $event->id ?? null,
                'store_id' => $storeId,
            ]);

            return 'ignored_mismatch';
        }

        $sessions = app(StripeCheckoutSessionService::class);

        switch ($event->type) {
            case 'checkout.session.expired':
                $sessions->mark($pending, StripeCheckoutSession::EXPIRED, 'session_expired');

                return 'expired';

            case 'checkout.session.async_payment_failed':
                $sessions->mark($pending, StripeCheckoutSession::FAILED, 'async_payment_failed');

                return 'failed';

            case 'checkout.session.completed':
                if (($session->payment_status ?? null) === 'unpaid' && $pending->capture_method !== 'manual') {
                    // Delayed payment method: the order waits for
                    // async_payment_succeeded.
                    $sessions->mark($pending, StripeCheckoutSession::AWAITING_PAYMENT);

                    return 'awaiting_payment';
                }

                return $this->createOrder($pending, $centralStore);

            case 'checkout.session.async_payment_succeeded':
                return $this->createOrder($pending, $centralStore);
        }

        return 'ignored';
    }

    private function createOrder(StripeCheckoutSession $pending, object $centralStore): string
    {
        if ($pending->order_id !== null) {
            return 'order_exists';
        }

        $response = app(OrderController::class)->completeCheckoutSessionFromWebhook($pending, $centralStore);
        $status = $response->getStatusCode();

        if ($status >= 500) {
            // Let Stripe redeliver; nothing was kept.
            throw new RuntimeException('The order for this Checkout Session could not be created yet (HTTP ' . $status . ').');
        }
        if ($status >= 400) {
            // A mismatched paid session whose payment could not be released
            // yet: Stripe redelivers, and the next attempt releases it (the
            // outcome is kept once final, so it never releases twice).
            $releaseStatus = $response->getData(true)['paymentReleaseStatus'] ?? null;
            if (in_array($releaseStatus, [StripeCheckoutSession::RELEASE_FAILED, StripeCheckoutSession::RELEASE_PENDING], true)) {
                throw new RuntimeException('The payment of this mismatched Checkout Session is not released yet (' . $releaseStatus . ').');
            }

            Log::warning('Stripe Checkout Session was not turned into an order.', [
                'store_id' => $pending->store_id,
                'checkout_session_id' => $pending->stripe_session_id,
                'http_status' => $status,
                'reason' => $response->getData(true)['reason'] ?? null,
            ]);

            return 'not_created_' . $status;
        }

        return 'order_created';
    }
}
