<?php

namespace App\Services;

use App\Models\StripeCheckoutSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Stripe\Checkout\Session;
use Stripe\Coupon;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;

/**
 * Stripe Checkout Sessions for the storefront (POST web/checkout/stripe-session).
 *
 * The session is created on the account that charges the currency (the
 * currency's connected account with Stripe-Account, or the platform account
 * when Stripe Connect is disabled) and the validated checkout payload is
 * kept as a pending checkout. Every later read of the session uses the
 * account and environment recorded on that pending checkout, never another.
 */
class StripeCheckoutSessionService
{
    /** Pending checkouts without an order are deleted this long after the session expired. */
    public const PRUNE_AFTER_EXPIRY_HOURS = 24;

    /**
     * Create the Checkout Session and its pending checkout.
     *
     * The receipt email and the "Order # ... for ..." description are set
     * on the payment once the order exists (OrderController), so the
     * receipt Stripe sends carries the order number.
     *
     * @param array{storeId:int, amount:int, currency:string, captureMethod:string, paymentMethodTypes:array, paymentMethodConfigurationId:?string, adaptivePricing:bool, statementDescriptor:?string, createCustomer:bool, stripeOptions:array, livemode:bool, productName:string, returnUrl:string, lineItems?:?array, discountAmount?:int} $quote
     */
    public function create(array $quote, array $payload, ?int $userId, ?string $cartSessionId): array
    {
        $options = $quote['stripeOptions'];
        $this->prune((int) $quote['storeId']);

        $pending = StripeCheckoutSession::create([
            'store_id' => $quote['storeId'],
            'reference' => (string) Str::uuid(),
            'stripe_account_id' => $options['stripe_account'] ?? null,
            'livemode' => $quote['livemode'],
            'currency' => strtoupper($quote['currency']),
            'amount' => $quote['amount'],
            'capture_method' => $quote['captureMethod'],
            'payload' => $payload,
            'user_id' => $userId,
            'cart_session_id' => $cartSessionId,
            'status' => StripeCheckoutSession::PENDING,
        ]);

        // Only what verifyPaid, the webhook and recovery read (the session
        // and its PaymentIntent): never removed. No order or customer data.
        $metadata = [
            'storeId' => (string) $quote['storeId'],
            'pendingCheckoutId' => $pending->reference,
        ];

        $paymentIntentData = array_filter([
            // Authorize-only stays authorize-only. Stripe then turns Adaptive
            // Pricing off, so it is never requested together with it.
            'capture_method' => $quote['captureMethod'] === 'manual' ? 'manual' : null,
            'statement_descriptor_suffix' => $quote['statementDescriptor'] ?: null,
            // This checkout's own shipping address on its own payment, never
            // on a (possibly shared) Stripe Customer. Billing stays what the
            // shopper enters in the Payment Element (billing_details).
            'shipping' => $quote['shipping'] ?? null,
            'metadata' => $metadata,
        ], fn ($value) => $value !== null);

        // Each product and the shipping as their own lines, with the order
        // discount as a single-use coupon, when they add up exactly to the
        // quoted amount (StripeOrderSummary); otherwise one order line.
        [$lineItems, $discounts] = $this->lineItems($quote, $options, $pending->reference);

        $parameters = array_filter([
            'ui_mode' => self::elementsUiMode(),
            'mode' => 'payment',
            'line_items' => $lineItems,
            'discounts' => $discounts,
            // No customer_email: the storefront sets it with
            // checkout.updateEmail, which is what lets Link recognise a
            // returning shopper.
            'payment_method_types' => $quote['paymentMethodConfigurationId'] ? null : $quote['paymentMethodTypes'],
            'payment_method_configuration' => $quote['paymentMethodConfigurationId'] ?: null,
            'excluded_payment_method_types' => $quote['paymentMethodConfigurationId'] ? $this->excludedTypes($quote['paymentMethodTypes']) : null,
            'adaptive_pricing' => ['enabled' => (bool) $quote['adaptivePricing']],
            'customer_creation' => $quote['createCustomer'] ? 'always' : null,
            'return_url' => $quote['returnUrl'],
            'payment_intent_data' => $paymentIntentData,
            'metadata' => $metadata,
        ], fn ($value) => $value !== null);

        try {
            try {
                $session = Session::create($parameters, array_merge($options, [
                    // One new session per call (the storefront abandons the old
                    // one); the key only makes the SDK's own retries safe.
                    'idempotency_key' => 'checkout_session_' . $pending->reference,
                ]));
            } catch (InvalidRequestException $exception) {
                if ($discounts === null || !str_starts_with((string) ($exception->getStripeParam() ?? ''), 'discounts')) {
                    throw $exception;
                }
                // Stripe refused the discount on this session (e.g. with
                // Adaptive Pricing): the whole order as one line instead.
                Log::warning('Stripe Checkout Session discount refused; one order line is used.', [
                    'store_id' => $quote['storeId'],
                    'stripe_error_param' => $exception->getStripeParam(),
                ]);
                $parameters['line_items'] = $this->orderLine($quote);
                unset($parameters['discounts']);
                $session = Session::create($parameters, array_merge($options, [
                    'idempotency_key' => 'checkout_session_' . $pending->reference . '_order_line',
                ]));
            }
        } catch (\Throwable $exception) {
            $pending->delete();

            throw $exception;
        }

        $pending->forceFill([
            'stripe_session_id' => $session->id,
            'expires_at' => isset($session->expires_at) ? \Carbon\Carbon::createFromTimestamp((int) $session->expires_at) : now()->addDay(),
        ])->save();

        return ['pending' => $pending, 'session' => $session];
    }

    /**
     * Request options for the account and environment the session was
     * created on. Fails instead of using any other account.
     */
    public function optionsFor(StripeCheckoutSession $pending): array
    {
        $live = (bool) $pending->livemode;

        if ($pending->stripe_account_id === null) {
            // Platform account: only while Stripe Connect is disabled.
            if (StripeConnectAccountResolver::connectEnabled()) {
                throw new RuntimeException('This checkout was created on the platform Stripe account, which is not used while Stripe Connect is enabled.');
            }
            $secret = config('services.stripe.secret');
            if (!StripePlatformKeys::secretMatches($secret, $live)) {
                throw new RuntimeException('The platform Stripe secret does not match the environment of this checkout.');
            }
            \Stripe\Stripe::setApiKey($secret);

            return [];
        }

        if (!StripeConnectAccountResolver::connectEnabled()) {
            throw new RuntimeException('This checkout was created on a connected Stripe account, but Stripe Connect is disabled.');
        }
        $environment = $live ? 'live' : 'sandbox';
        $secret = config("services.stripe.connect.{$environment}.secret");
        if (!StripePlatformKeys::secretMatches($secret, $live)) {
            throw new RuntimeException("The Stripe {$environment} platform secret is not configured for this checkout.");
        }
        \Stripe\Stripe::setApiKey($secret);

        return ['stripe_account' => $pending->stripe_account_id];
    }

    /**
     * Read the session and its PaymentIntent from Stripe and decide whether
     * the order may be created.
     *
     * @return array{paid: bool, reason: ?string, session: ?Session, intent: ?PaymentIntent, options: array}
     */
    public function verifyPaid(StripeCheckoutSession $pending): array
    {
        $options = $this->optionsFor($pending);
        $result = fn (bool $paid, ?string $reason, ?Session $session = null, ?PaymentIntent $intent = null) => [
            'paid' => $paid, 'reason' => $reason, 'session' => $session, 'intent' => $intent, 'options' => $options,
        ];

        try {
            $session = Session::retrieve((string) $pending->stripe_session_id, $options);
        } catch (InvalidRequestException $exception) {
            if (($exception->getError()->code ?? null) === 'resource_missing') {
                return $result(false, 'session_not_found');
            }

            throw $exception;
        }

        $metadata = $session->metadata ?? null;
        if (($session->id ?? null) !== $pending->stripe_session_id
            || (string) ($metadata['storeId'] ?? '') !== (string) $pending->store_id
            || (string) ($metadata['pendingCheckoutId'] ?? '') !== (string) $pending->reference) {
            return $result(false, 'session_mismatch', $session);
        }
        if ((int) ($session->amount_total ?? -1) !== (int) $pending->amount
            || strtolower((string) ($session->currency ?? '')) !== strtolower($pending->currency)) {
            return $result(false, 'amount_mismatch', $session);
        }
        if (($session->status ?? null) === 'expired') {
            return $result(false, 'session_expired', $session);
        }
        if (($session->status ?? null) !== 'complete') {
            return $result(false, 'session_not_complete', $session);
        }

        $intentId = is_string($session->payment_intent ?? null)
            ? $session->payment_intent
            : ($session->payment_intent->id ?? null);
        if (!is_string($intentId) || !str_starts_with($intentId, 'pi_')) {
            return $result(false, 'awaiting_payment', $session);
        }
        $intent = PaymentIntent::retrieve($intentId, $options);

        if ((int) ($intent->amount ?? -1) !== (int) $pending->amount
            || strtolower((string) ($intent->currency ?? '')) !== strtolower($pending->currency)) {
            return $result(false, 'amount_mismatch', $session, $intent);
        }

        $manual = $pending->capture_method === 'manual';
        if ($manual && $intent->status === 'requires_capture') {
            return $result(true, null, $session, $intent);
        }
        if (!$manual && $intent->status === 'succeeded' && ($session->payment_status ?? null) === 'paid') {
            return $result(true, null, $session, $intent);
        }
        if (in_array($intent->status, ['processing', 'requires_action', 'requires_confirmation'], true)
            || ($session->payment_status ?? null) === 'unpaid') {
            return $result(false, 'awaiting_payment', $session, $intent);
        }

        return $result(false, 'payment_not_successful', $session, $intent);
    }

    /**
     * A Checkout Session that can never become an order because Stripe's
     * session or PaymentIntent does not match the pending checkout
     * (verifyPaid reason amount_mismatch or session_mismatch).
     *
     * The failure is recorded on the pending checkout with the Stripe IDs.
     * The payment is released (authorization canceled, charge refunded) only
     * when Stripe confirms the PaymentIntent belongs to this pending checkout
     * and store (session and intent metadata, account, environment) and no
     * payment row uses it. Anything that cannot be proven is left for manual
     * review and never refunded. The row is locked while this runs and a
     * final outcome is kept, so place-order, its retries and the webhook
     * release at most once and all report the same result; the Stripe
     * idempotency keys are the ones releaseUnrecordedIntent uses.
     *
     * @param array{paid: bool, reason: ?string, session: ?Session, intent: ?PaymentIntent, options: array} $verification
     */
    public function recoverUnmatchedPayment(StripeCheckoutSession $pending, array $verification): StripeCheckoutSession
    {
        return DB::connection('tenant')->transaction(function () use ($pending, $verification) {
            $locked = StripeCheckoutSession::whereKey($pending->id)->lockForUpdate()->first();
            if (!$locked || $locked->order_id !== null
                || in_array($locked->payment_release_status, StripeCheckoutSession::FINAL_RELEASE_STATUSES, true)) {
                return $locked ?? $pending;
            }

            $reason = (string) $verification['reason'];
            $session = $verification['session'] ?? null;
            $options = $verification['options'] ?? [];
            $sessionIntentId = is_string($session->payment_intent ?? null)
                ? $session->payment_intent
                : ($session->payment_intent->id ?? null);
            $details = array_filter([
                'reason' => $reason,
                'stripeSessionId' => $locked->stripe_session_id,
                'stripeAccountId' => $locked->stripe_account_id,
                'livemode' => (bool) $locked->livemode,
                'expectedAmount' => (int) $locked->amount,
                'expectedCurrency' => $locked->currency,
                'sessionAmount' => isset($session->amount_total) ? (int) $session->amount_total : null,
                'sessionCurrency' => isset($session->currency) ? strtoupper((string) $session->currency) : null,
                'sessionStatus' => $session->status ?? null,
                'sessionMetadata' => $this->metadataOf($session),
                'paymentIntentId' => is_string($sessionIntentId) ? $sessionIntentId : null,
                'checkedAt' => now()->toIso8601String(),
            ], fn ($value) => $value !== null);

            [$status, $reference, $intentDetails] = $this->releaseUnmatched($locked, $reason, $session, $sessionIntentId, $options);
            $details += $intentDetails;

            $final = in_array($status, StripeCheckoutSession::FINAL_RELEASE_STATUSES, true);
            $attributes = [
                'failure_reason' => $reason,
                'payment_intent_id' => $details['paymentIntentId'] ?? $locked->payment_intent_id,
                'payment_release_status' => $status,
                'payment_release_reference' => $reference,
                'payment_release_details' => $details,
            ];
            if ($final) {
                // Never an order from this checkout; a later call or event
                // returns this outcome without asking Stripe again.
                $attributes['status'] = StripeCheckoutSession::FAILED;
            }
            if (in_array($status, [StripeCheckoutSession::RELEASE_CANCELED, StripeCheckoutSession::RELEASE_REFUNDED], true)) {
                $attributes['payment_released_at'] = now();
                // Released: the shopper's data is no longer needed. Kept for
                // manual review so support can contact the shopper.
                $attributes['payload'] = null;
            }
            $locked->forceFill($attributes)->save();

            $context = [
                'store_id' => $locked->store_id,
                'checkout_session_id' => $locked->stripe_session_id,
                'payment_intent_id' => $attributes['payment_intent_id'],
                'stripe_account_id' => $locked->stripe_account_id,
                'reason' => $reason,
                'payment_release_status' => $status,
                'failed_checks' => $details['failedChecks'] ?? null,
            ];
            if (in_array($status, [StripeCheckoutSession::RELEASE_CANCELED, StripeCheckoutSession::RELEASE_REFUNDED, StripeCheckoutSession::RELEASE_NOT_CHARGED], true)) {
                Log::warning('Released the payment of a Stripe Checkout Session that does not match its pending checkout.', $context);
            } else {
                Log::critical('Stripe Checkout Session payment does not match its pending checkout and was not released; review it manually.', $context);
            }

            return $locked;
        });
    }

    /**
     * Release the session's payment if it provably belongs to this pending
     * checkout. Never throws.
     *
     * @return array{0: string, 1: ?string, 2: array} release status, refund or intent ID, details
     */
    private function releaseUnmatched(StripeCheckoutSession $pending, string $reason, ?Session $session, ?string $sessionIntentId, array $options): array
    {
        $failedChecks = [];
        if ($reason !== 'amount_mismatch') {
            // session_mismatch: the session's metadata names another store
            // or checkout, so the money cannot be attributed to this one.
            $failedChecks[] = 'session_metadata';
        }
        if ($session === null || ($session->id ?? null) !== $pending->stripe_session_id) {
            $failedChecks[] = 'session_id';
        }
        $sessionMetadata = $this->metadataOf($session);
        if ((string) ($sessionMetadata['storeId'] ?? '') !== (string) $pending->store_id
            || (string) ($sessionMetadata['pendingCheckoutId'] ?? '') !== (string) $pending->reference) {
            $failedChecks[] = 'session_metadata';
        }
        if ($session !== null && isset($session->livemode) && (bool) $session->livemode !== (bool) $pending->livemode) {
            $failedChecks[] = 'session_livemode';
        }
        // The objects were read with this pending checkout's own account.
        if ((string) ($options['stripe_account'] ?? '') !== (string) ($pending->stripe_account_id ?? '')) {
            $failedChecks[] = 'stripe_account';
        }
        $failedChecks = array_values(array_unique($failedChecks));
        if ($failedChecks !== []) {
            return [StripeCheckoutSession::RELEASE_MANUAL_REVIEW, null, ['failedChecks' => $failedChecks]];
        }

        if (!is_string($sessionIntentId) || !str_starts_with($sessionIntentId, 'pi_')) {
            // Nothing was charged (yet): checked again on the next call.
            return [StripeCheckoutSession::RELEASE_NOT_CHARGED, null, []];
        }

        try {
            // Current state, read again on the same account.
            $intent = PaymentIntent::retrieve($sessionIntentId, $options);
        } catch (\Throwable $exception) {
            return [StripeCheckoutSession::RELEASE_FAILED, null, ['releaseError' => get_class($exception)]];
        }

        $intentMetadata = $this->metadataOf($intent);
        $intentDetails = array_filter([
            'paymentIntentStatus' => $intent->status ?? null,
            'paymentIntentAmount' => isset($intent->amount) ? (int) $intent->amount : null,
            'paymentIntentCurrency' => isset($intent->currency) ? strtoupper((string) $intent->currency) : null,
            'paymentIntentMetadata' => $intentMetadata,
        ], fn ($value) => $value !== null);

        if (($intent->id ?? null) !== $sessionIntentId) {
            $failedChecks[] = 'payment_intent_id';
        }
        if ((string) ($intentMetadata['storeId'] ?? '') !== (string) $pending->store_id
            || (string) ($intentMetadata['pendingCheckoutId'] ?? '') !== (string) $pending->reference) {
            $failedChecks[] = 'payment_intent_metadata';
        }
        if (!isset($intent->livemode) || (bool) $intent->livemode !== (bool) $pending->livemode) {
            $failedChecks[] = 'payment_intent_livemode';
        }
        // A payment row means an order holds this money: never release it.
        if (\App\Models\Payment::where('stripe_session_id', $sessionIntentId)->exists()
            || \App\Models\Payment::where('stripe_checkout_session_id', $pending->stripe_session_id)->exists()) {
            $failedChecks[] = 'payment_recorded';
        }
        if ($failedChecks !== []) {
            return [StripeCheckoutSession::RELEASE_MANUAL_REVIEW, null, $intentDetails + ['failedChecks' => $failedChecks]];
        }

        try {
            switch ($intent->status) {
                case 'canceled':
                    return [StripeCheckoutSession::RELEASE_CANCELED, $intent->id, $intentDetails];

                case 'requires_capture':
                case 'requires_payment_method':
                case 'requires_confirmation':
                case 'requires_action':
                    $intent->cancel([], array_merge($options, ['idempotency_key' => 'release_cancel_' . $intent->id]));

                    return [StripeCheckoutSession::RELEASE_CANCELED, $intent->id, $intentDetails];

                case 'succeeded':
                    try {
                        $refund = \Stripe\Refund::create(
                            ['payment_intent' => $intent->id],
                            array_merge($options, ['idempotency_key' => 'release_refund_' . $intent->id])
                        );
                    } catch (InvalidRequestException $exception) {
                        if (($exception->getError()->code ?? null) === 'charge_already_refunded') {
                            return [StripeCheckoutSession::RELEASE_REFUNDED, null, $intentDetails];
                        }

                        throw $exception;
                    }

                    return [StripeCheckoutSession::RELEASE_REFUNDED, $refund->id ?? null, $intentDetails];

                case 'processing':
                    // Not final yet: released on the next call or event.
                    return [StripeCheckoutSession::RELEASE_PENDING, null, $intentDetails];
            }
        } catch (\Throwable $exception) {
            return [StripeCheckoutSession::RELEASE_FAILED, null, $intentDetails + ['releaseError' => get_class($exception)]];
        }

        return [StripeCheckoutSession::RELEASE_MANUAL_REVIEW, null, $intentDetails + ['failedChecks' => ['payment_intent_status']]];
    }

    /** @return array<string, string> a Stripe object's metadata as a plain array */
    private function metadataOf(?object $stripeObject): array
    {
        $metadata = $stripeObject->metadata ?? null;
        if ($metadata instanceof \Stripe\StripeObject) {
            $metadata = $metadata->toArray();
        }

        return is_array($metadata) ? array_map('strval', array_filter($metadata, 'is_scalar')) : [];
    }

    /** Record a non-final or failed outcome (never on a checkout that has its order). */
    public function mark(StripeCheckoutSession $pending, string $status, ?string $reason = null): void
    {
        $fresh = StripeCheckoutSession::whereKey($pending->id)->first();
        if (!$fresh || $fresh->order_id !== null) {
            return;
        }
        // A released or reviewed mismatch keeps its recorded outcome.
        if (in_array($fresh->payment_release_status, StripeCheckoutSession::FINAL_RELEASE_STATUSES, true)) {
            return;
        }

        $attributes = ['status' => $status, 'failure_reason' => $reason];
        if (in_array($status, [StripeCheckoutSession::EXPIRED, StripeCheckoutSession::FAILED], true)) {
            // No order will be created from it: drop the shopper's data.
            $attributes['payload'] = null;
        }
        $fresh->forceFill($attributes)->save();
    }

    /**
     * Delete this store's pending checkouts that can no longer become an
     * order: their Stripe session expired more than a day ago, or creating
     * the session failed. Paid checkouts and checkouts awaiting a delayed
     * payment are kept.
     */
    public function prune(int $storeId): int
    {
        try {
            return StripeCheckoutSession::where('store_id', $storeId)
                ->whereNull('order_id')
                // Mismatched paid sessions are kept as the record of what
                // happened to their payment.
                ->whereNull('payment_release_status')
                ->where(function ($query) {
                    $query->where(function ($expired) {
                        $expired->whereIn('status', [
                            StripeCheckoutSession::PENDING,
                            StripeCheckoutSession::EXPIRED,
                            StripeCheckoutSession::FAILED,
                        ])->where('expires_at', '<', now()->subHours(self::PRUNE_AFTER_EXPIRY_HOURS));
                    })->orWhere(function ($orphan) {
                        $orphan->whereNull('stripe_session_id')->where('created_at', '<', now()->subHour());
                    });
                })
                ->limit(200)
                ->delete();
        } catch (\Throwable $exception) {
            Log::warning('Stripe pending checkouts could not be pruned.', [
                'store_id' => $storeId,
                'exception_type' => get_class($exception),
            ]);

            return 0;
        }
    }

    /** Payment method types to exclude when a Payment Method Configuration decides the methods. */
    private function excludedTypes(array $allowed): array
    {
        $excluded = ['klarna'];
        if (!in_array('link', $allowed, true)) {
            $excluded[] = 'link';
        }

        return $excluded;
    }

    /**
     * The Checkout Elements ui_mode for the Stripe API version this SDK
     * sends. Stripe renamed the same mode from "custom" (API 2025-x.basil,
     * stripe-php 17, what composer.lock installs) to "elements" (stripe-php
     * 20, API dahlia); each API version rejects the other name with a 400.
     * The installed SDK's own constants match the version it pins.
     */
    public static function elementsUiMode(): string
    {
        $session = \Stripe\Checkout\Session::class;
        if (defined($session . '::UI_MODE_ELEMENTS')) {
            return constant($session . '::UI_MODE_ELEMENTS');
        }
        if (defined($session . '::UI_MODE_CUSTOM')) {
            return constant($session . '::UI_MODE_CUSTOM');
        }

        return 'custom';
    }

    /**
     * The quote's itemized lines, used only when they total the quoted
     * amount exactly; otherwise the single order line.
     */
    /**
     * The session's line items and discounts: the itemized lines when they
     * minus the order discount add up exactly to the quoted amount, the
     * discount as a single-use coupon on the session's own account (Stripe
     * has no negative line items); otherwise one line for the whole order.
     *
     * @return array{0: array<int, array>, 1: ?array<int, array>}
     */
    private function lineItems(array $quote, array $options, string $reference): array
    {
        $items = $quote['lineItems'] ?? null;
        $discount = max(0, (int) ($quote['discountAmount'] ?? 0));
        if (is_array($items) && $items !== []) {
            $total = 0;
            foreach ($items as $item) {
                $total += (int) ($item['price_data']['unit_amount'] ?? 0) * (int) ($item['quantity'] ?? 0);
            }
            if ($total - $discount === (int) $quote['amount']) {
                if ($discount === 0) {
                    return [$items, null];
                }
                $coupon = $this->orderDiscountCoupon($quote, $discount, $options, $reference);
                if ($coupon !== null) {
                    return [$items, [['coupon' => $coupon]]];
                }
            }
        }

        return [$this->orderLine($quote), null];
    }

    /** The whole order as one line. */
    private function orderLine(array $quote): array
    {
        return [[
            'price_data' => [
                'currency' => strtolower($quote['currency']),
                'unit_amount' => $quote['amount'],
                'product_data' => ['name' => $quote['productName']],
            ],
            'quantity' => 1,
        ]];
    }

    /**
     * A coupon for this one checkout's discount (amount off, in the order
     * currency, redeemable once, expiring with the session). Null when
     * Stripe refuses it: the order is then shown as one line.
     */
    private function orderDiscountCoupon(array $quote, int $discount, array $options, string $reference): ?string
    {
        try {
            $coupon = Coupon::create([
                'amount_off' => $discount,
                'currency' => strtolower($quote['currency']),
                'duration' => 'once',
                'max_redemptions' => 1,
                'redeem_by' => now()->addHours(25)->getTimestamp(),
                'name' => 'Order discount',
            ], array_merge($options, ['idempotency_key' => 'checkout_coupon_' . $reference]));

            return is_string($coupon->id ?? null) ? $coupon->id : null;
        } catch (\Throwable $exception) {
            Log::warning('Stripe Checkout Session discount coupon could not be created; one order line is used.', [
                'store_id' => $quote['storeId'],
                'exception_type' => get_class($exception),
            ]);

            return null;
        }
    }
}
