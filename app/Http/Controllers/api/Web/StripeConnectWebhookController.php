<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\OrderTimeline;
use App\Models\Payment;
use App\Services\StripeAccountStatusService;
use App\Services\StripeCurrencyConnectionService;
use App\Services\StripeRefundWebhookRecorder;
use App\Services\StripeWebhookEventLedger;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Webhook;

class StripeConnectWebhookController extends Controller
{
    public function __construct(private TenantCredentialResolver $tenantResolver) {}

    public function handle(Request $request)
    {
        // One platform Connect endpoint per Stripe mode, each with its own
        // signing secret: STRIPE_CONNECT_WEBHOOK_SECRET (test-mode endpoint)
        // and STRIPE_LIVE_CONNECT_WEBHOOK_SECRET (live-mode endpoint).
        $secrets = array_filter([
            'sandbox' => config('services.stripe.connect.webhook_secret'),
            'live' => config('services.stripe.connect.live_webhook_secret'),
        ], fn ($secret) => is_string($secret) && $secret !== '');

        if (!$secrets) {
            Log::error('Stripe Connect webhook secret is not configured.');
            return response()->json(['error' => 'Webhook is not configured.'], 500);
        }

        $event = null;
        $signedBy = null;
        foreach ($secrets as $endpoint => $secret) {
            try {
                $event = Webhook::constructEvent(
                    $request->getContent(),
                    (string) $request->header('Stripe-Signature'),
                    $secret
                );
                $signedBy = $endpoint;
                break;
            } catch (\UnexpectedValueException $e) {
                return response()->json(['error' => 'Invalid webhook signature or payload.'], 400);
            } catch (\Stripe\Exception\SignatureVerificationException $e) {
                // Try the other environment's secret.
            }
        }
        if (!$event) {
            return response()->json(['error' => 'Invalid webhook signature or payload.'], 400);
        }

        $eventLivemode = (bool) ($event->livemode ?? false);
        // Stripe sends test-mode events to a live Connect endpoint too, but
        // never live events to a test-mode endpoint: a live event signed with
        // the test endpoint's secret is refused. (With only one secret set,
        // older single-secret setups keep working.)
        if ($eventLivemode && $signedBy === 'sandbox' && isset($secrets['live'])) {
            Log::warning('Stripe Connect live event signed with the test-mode endpoint secret.', [
                'event_id' => $event->id ?? null,
            ]);
            return response()->json(['error' => 'Invalid webhook signature or payload.'], 400);
        }

        $accountId = $event->account ?? null;
        if (!$accountId) {
            // This endpoint is exclusively for connected-account events.
            return response()->json(['received' => true]);
        }

        // The owning store comes from stripe_currency_accounts (store_id =
        // stores.legacy_store_id), every currency row of the account
        // considered. Only the pre-registry store-wide connection falls back
        // to stores.stripe_account_id, and only for an account with no
        // currency mapping at all. An account claimed by more than one store
        // is never routed to any of them.
        $accountMappings = DB::connection('central')
            ->table('stripe_currency_accounts')
            ->where('stripe_account_id', $accountId)
            ->get();
        $ownerStoreIds = $accountMappings->pluck('store_id')->map(fn ($id) => (int) $id)->unique()->values();
        if ($ownerStoreIds->count() > 1) {
            Log::error('Stripe Connect webhook account is mapped to more than one store; event not applied.', [
                'stripe_account_id' => $accountId,
                'event_id' => $event->id,
                'store_ids' => $ownerStoreIds->all(),
            ]);
            return response()->json(['received' => true, 'ignored' => 'ambiguous_account']);
        }

        if ($ownerStoreIds->isNotEmpty()) {
            $store = DB::connection('central')->table('stores')
                ->where('legacy_store_id', $ownerStoreIds->first())
                ->where('provisioning_status', 'active')
                ->first();
            $environmentMatches = $accountMappings->contains(fn ($mapping) => (bool) $mapping->livemode === $eventLivemode);
        } else {
            $legacyStores = DB::connection('central')->table('stores')
                ->where('stripe_account_id', $accountId)
                ->where('provisioning_status', 'active')
                ->limit(2)
                ->get();
            if ($legacyStores->count() > 1) {
                Log::error('Stripe Connect webhook account is the store-wide account of more than one store; event not applied.', [
                    'stripe_account_id' => $accountId,
                    'event_id' => $event->id,
                ]);
                return response()->json(['received' => true, 'ignored' => 'ambiguous_account']);
            }
            $store = $legacyStores->first();
            $environmentMatches = $store !== null && $store->stripe_livemode !== null
                && (bool) $store->stripe_livemode === $eventLivemode;
        }

        if (!$store) {
            Log::warning('Stripe Connect webhook account is not mapped to an active store.', [
                'stripe_account_id' => $accountId,
                'event_id' => $event->id,
            ]);
            return response()->json(['received' => true]);
        }
        if (!$environmentMatches) {
            // E.g. a test-mode event delivered to the live endpoint for an
            // account connected in live mode (or the reverse). Acknowledged
            // so Stripe does not retry it; never applied to the other
            // environment's connection.
            Log::warning('Stripe Connect webhook environment does not match the account connection; event ignored.', [
                'event_id' => $event->id,
                'store_id' => $store->legacy_store_id ?? null,
                'event_livemode' => $eventLivemode,
            ]);
            return response()->json(['received' => true, 'ignored' => 'environment_mismatch']);
        }

        $ledger = app(StripeWebhookEventLedger::class);
        $claimedEventId = null;
        $storeId = null;

        try {
            $this->tenantResolver->connectByStoreHash($store->store_hash);
            $storeId = app(\App\Services\StoreIdentity::class)->storeId($store);
            if ($storeId === null) {
                throw new \RuntimeException('The store has no store ID (legacy_store_id).');
            }
            $object = $event->data->object ?? null;

            // Apply each Stripe event at most once (Stripe redelivers).
            $claim = $ledger->claim($storeId, $event, 'connect');
            if ($claim === StripeWebhookEventLedger::DUPLICATE) {
                return response()->json(['received' => true, 'duplicate' => true]);
            }
            if ($claim === StripeWebhookEventLedger::IN_PROGRESS) {
                return response()->json(['error' => 'Event is being processed.'], 409);
            }
            $claimedEventId = (string) $event->id;
            if (!$ledger->ownsClaim($storeId, $claimedEventId)) {
                return response()->json(['error' => 'Event claim ownership was lost.'], 409);
            }

            if (\App\Services\StripeCheckoutSessionWebhook::handles($event)) {
                // Storefront Checkout Session on this connected account.
                app(\App\Services\StripeCheckoutSessionWebhook::class)->handle($event, $storeId, $store, (string) $accountId);

                if (!$ledger->markProcessed($storeId, $claimedEventId)) {
                    return response()->json(['error' => 'Event claim ownership was lost.'], 409);
                }
                $claimedEventId = null;

                return response()->json(['received' => true]);
            }

            if ($event->type === 'account.application.deauthorized') {
                // The merchant revoked access in Stripe: close every local
                // connection to this account. Payments keep their snapshot.
                $closed = app(StripeCurrencyConnectionService::class)->markRevoked($storeId, (string) $accountId);
                Log::warning('Stripe Connect account access revoked by merchant.', [
                    'event_id' => $event->id,
                    'store_id' => $storeId,
                    'stripe_account_id' => $accountId,
                    'connections_closed' => $closed,
                ]);
            } elseif ($event->type === 'account.updated' && is_object($object)) {
                // Only the connections of the event's own environment.
                $eventLivemode = isset($event->livemode) ? (bool) $event->livemode : null;
                app(StripeCurrencyConnectionService::class)->recordAccountStatus(
                    $storeId,
                    (string) $accountId,
                    app(StripeAccountStatusService::class)->fromAccountObject($object, null),
                    $eventLivemode
                );
                // Capabilities changed in Stripe: re-check every payment
                // option of this account (domain and configuration too)
                // after the response, read from Stripe (the event may be
                // older than the account's current state). Never throttled.
                app(\App\Services\StripeWalletEligibilityRefresher::class)
                    ->scheduleForStore($storeId, (string) $accountId, $eventLivemode);
            } elseif ($event->type === 'capability.updated') {
                // A capability (card_payments, link_payments, ...) has a new
                // status or requirements: the same full re-check of this
                // account in the event's environment, read from Stripe.
                app(\App\Services\StripeWalletEligibilityRefresher::class)
                    ->scheduleForStore($storeId, (string) $accountId, isset($event->livemode) ? (bool) $event->livemode : null);
            }

            // Charge events (e.g. charge.refunded) reference their intent.
            $intentId = ($object->object ?? null) === 'charge'
                ? ($object->payment_intent ?? null)
                : ($object->id ?? null);

            if (is_string($intentId) && str_starts_with($intentId, 'pi_')) {
                $payment = Payment::where('stripe_session_id', $intentId)->first();

                // The payment must belong to an order of this store.
                if ($payment && $payment->order && (int) $payment->order->store_id !== (int) $storeId) {
                    $payment = null;
                }

                // ECOMAPI-14: never apply an intent in a different currency.
                if ($payment && ($object->object ?? null) === 'payment_intent'
                    && !\App\Services\StripeWebhookPaymentGuard::intentMatchesPayment($payment, $object, (string) $event->id)) {
                    $payment = null;
                }

                if ($payment) {
                    $expectedAccount = $payment->stripe_account_id ?: $store->stripe_account_id;
                    if (!$expectedAccount || !hash_equals((string) $expectedAccount, (string) $accountId)) {
                        Log::warning('Stripe Connect webhook account does not match payment snapshot.', [
                            'event_id' => $event->id,
                            'payment_id' => $payment->id,
                        ]);
                        // Deliberately ignored: record it so redelivery is a no-op.
                        if (!$ledger->markProcessed($storeId, $claimedEventId)) {
                            return response()->json(['error' => 'Event claim ownership was lost.'], 409);
                        }
                        $claimedEventId = null;

                        return response()->json(['received' => true]);
                    }
                    if ($event->type === 'charge.refunded') {
                        app(StripeRefundWebhookRecorder::class)->record($payment, $object, $storeId);
                    } elseif ($event->type === 'payment_intent.amount_capturable_updated') {
                        if (\App\Services\StripeWebhookPaymentGuard::paymentIsOpen($payment)) {
                            $payment->update(['payment_status' => 'authorized']);
                        }
                    } elseif ($event->type === 'payment_intent.succeeded') {
                        // ECOMAPI-14: a late success must not reopen a refunded
                        // or cancelled payment or move a shipped order.
                        if (\App\Services\StripeWebhookPaymentGuard::paymentIsOpen($payment)) {
                            $payment->update(['payment_status' => 'completed']);
                            $order = $payment->order;

                            if (\App\Services\StripeWebhookPaymentGuard::orderAwaitsPayment($order)) {
                                $previousStatus = $order->status;
                                $order->update(['status' => 'Awaiting Fulfillment']);

                                try {
                                    OrderTimeline::addEvent(
                                        $order->id,
                                        $storeId,
                                        'payment_captured',
                                        'Payment captured successfully.',
                                        [
                                            'source' => 'Stripe Connect',
                                            'payment_intent' => $intentId,
                                            'amount' => app(\App\Services\CurrencyPrecision::class)->format(
                                                app(\App\Services\CurrencyConverter::class)->fromMinorUnits($object->amount_received ?? $object->amount ?? 0, (string) ($object->currency ?? '')),
                                                $storeId,
                                                strtoupper((string) ($object->currency ?? ''))
                                            ),
                                        ],
                                        'payment'
                                    );
                                    OrderTimeline::addEvent(
                                        $order->id,
                                        $storeId,
                                        'status_changed',
                                        'Order status changed',
                                        [
                                            'previous_status' => $previousStatus,
                                            'new_status' => 'Awaiting Fulfillment',
                                        ],
                                        'dot'
                                    );
                                } catch (\Throwable $e) {
                                    Log::warning('Stripe Connect timeline update failed.', [
                                        'event_id' => $event->id,
                                        'error' => $e->getMessage(),
                                    ]);
                                }
                            }
                        }
                    } elseif ($event->type === 'payment_intent.canceled') {
                        if (in_array($payment->payment_status, ['pending', 'authorized'], true)) {
                            $payment->update(['payment_status' => 'expired']);
                            if (\App\Services\StripeWebhookPaymentGuard::orderAwaitsPayment($payment->order)) {
                                $payment->order->update(['status' => 'Payment Expired']);
                            }
                        }
                    } elseif ($event->type === 'payment_intent.payment_failed') {
                        if (\App\Services\StripeWebhookPaymentGuard::paymentIsOpen($payment)) {
                            $alreadyFailed = $payment->payment_status === 'failed';
                            $payment->update(['payment_status' => 'failed']);
                            if (\App\Services\StripeWebhookPaymentGuard::orderAwaitsPayment($payment->order)) {
                                $payment->order->update(['status' => 'Payment Failed']);
                            }

                            // System log once (Stripe may retry the same event).
                            if (!$alreadyFailed) {
                                $failedOrder = $payment->order;
                                \App\Services\StoreLogService::paymentFailed(
                                    $failedOrder,
                                    $storeId,
                                    $object->last_payment_error->message ?? 'Payment failed (Stripe webhook)',
                                    array_filter([
                                        'transaction_id' => $intentId,
                                        'error_code'     => $object->last_payment_error->code ?? null,
                                        'decline_code'   => $object->last_payment_error->decline_code ?? null,
                                        'amount'         => isset($object->amount) ? (float) app(\App\Services\CurrencyConverter::class)->fromMinorUnits($object->amount, (string) ($object->currency ?? '')) : null,
                                        'currency'       => isset($object->currency) ? strtoupper($object->currency) : null,
                                        'payment_method' => 'card',
                                        'source'         => 'webhook',
                                    ], fn ($v) => $v !== null),
                                    ['email' => $failedOrder ? ($failedOrder->billing_address['email'] ?? null) : null]
                                );
                            }
                        }
                    }
                }
            }

            if (!$ledger->markProcessed($storeId, $claimedEventId)) {
                return response()->json(['error' => 'Event claim ownership was lost.'], 409);
            }
            $claimedEventId = null;

            return response()->json(['received' => true]);
        } catch (\Throwable $e) {
            // Let Stripe redeliver an event whose processing failed.
            if ($claimedEventId !== null && $storeId !== null) {
                try {
                    $ledger->release($storeId, $claimedEventId);
                } catch (\Throwable $releaseError) {
                    // The event stays claimed: Stripe's redeliveries are then
                    // refused as in progress. Make it visible for follow-up.
                    report($releaseError);
                    Log::critical('Stripe Connect webhook claim could not be released; redeliveries of this event are refused until the claim goes stale.', [
                        'store_id' => $storeId,
                        'event_id' => $claimedEventId,
                    ]);
                }
            }

            Log::error('Stripe Connect webhook processing failed.', [
                'event_id' => $event->id,
                'event_type' => $event->type,
                'stripe_account_id' => $accountId,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Webhook processing failed.'], 500);
        } finally {
            $this->tenantResolver->disconnect();
        }
    }
}
