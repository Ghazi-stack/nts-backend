<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;

/** Stripe operations that must share one currency-specific Connect account context. */
class StripeConnectedPaymentService
{
    public function isPaymentMethodAvailable(string $paymentMethodId, array $stripeOptions): bool
    {
        return $this->findPaymentMethod($paymentMethodId, $stripeOptions) !== null;
    }

    /**
     * The PaymentMethod as seen from this account context, or null when it
     * does not exist there (created for another account or environment).
     */
    public function findPaymentMethod(string $paymentMethodId, array $stripeOptions): ?PaymentMethod
    {
        $this->requireConnectedAccount($stripeOptions);

        try {
            return PaymentMethod::retrieve($paymentMethodId, $stripeOptions);
        } catch (InvalidRequestException $exception) {
            if (($exception->getError()->code ?? null) === 'resource_missing') {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Customer of a PaymentIntent in this account context, or null when it
     * has none or does not exist here (resumePaymentIntent then rejects it).
     */
    public function paymentIntentCustomer(string $paymentIntentId, array $stripeOptions): ?string
    {
        $this->requireConnectedAccount($stripeOptions);

        try {
            $intent = PaymentIntent::retrieve($paymentIntentId, $this->withoutIdempotencyKey($stripeOptions));
        } catch (InvalidRequestException $exception) {
            if (($exception->getError()->code ?? null) === 'resource_missing') {
                return null;
            }

            throw $exception;
        }

        return StripeCheckoutCustomers::customerOf($intent);
    }

    public function createPaymentIntent(array $parameters, array $stripeOptions): PaymentIntent
    {
        $this->requireConnectedAccount($stripeOptions);

        try {
            $intent = PaymentIntent::create($parameters, $stripeOptions);
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            // The itemized summary is informational: an account or API
            // version that rejects amount_details must never block the
            // payment. Stripe created nothing for the rejected request, so
            // it is sent once more without it (under its own key).
            $param = (string) $e->getStripeParam();
            if (!isset($parameters['amount_details']) || !str_starts_with($param, 'amount_details')) {
                throw $e;
            }
            Log::warning('Stripe rejected the PaymentIntent order summary; charging without it.', [
                'stripe_param' => $param,
                'stripe_account' => $stripeOptions['stripe_account'] ?? null,
            ]);
            unset($parameters['amount_details']);
            if (isset($stripeOptions['idempotency_key'])) {
                $stripeOptions['idempotency_key'] .= '_nosummary';
            }
            $intent = PaymentIntent::create($parameters, $stripeOptions);
        }

        // A retried Idempotency-Key replays Stripe's original response,
        // which can be stale (e.g. still requires_action after 3D Secure, or
        // authorized although since canceled). Read the current state.
        $response = $intent->getLastResponse();
        if ($response && strtolower((string) ($response->headers['Idempotent-Replayed'] ?? '')) === 'true') {
            $intent = PaymentIntent::retrieve($intent->id, $this->withoutIdempotencyKey($stripeOptions));
        }

        return $intent;
    }

    /**
     * Release money held or taken for an intent whose order was never saved
     * (the checkout rolled back after Stripe succeeded). An authorization is
     * canceled; a captured payment is refunded. If a payment row references
     * the intent, the order exists and nothing is done. Never throws.
     */
    public function releaseUnrecordedIntent(?PaymentIntent $intent, array $stripeOptions, string $reason): void
    {
        if (!$intent || empty($intent->id)) {
            return;
        }

        $options = $this->withoutIdempotencyKey($stripeOptions);

        try {
            if (\App\Models\Payment::where('stripe_session_id', $intent->id)->exists()) {
                return;
            }

            $current = PaymentIntent::retrieve($intent->id, $options);
            if (in_array($current->status, ['requires_capture', 'requires_confirmation', 'requires_action', 'requires_payment_method'], true)) {
                $current->cancel([], array_merge($options, ['idempotency_key' => 'release_cancel_' . $current->id]));
            } elseif ($current->status === 'succeeded') {
                \Stripe\Refund::create(
                    ['payment_intent' => $current->id],
                    array_merge($options, ['idempotency_key' => 'release_refund_' . $current->id])
                );
            }

            \Illuminate\Support\Facades\Log::warning('Released Stripe payment for an order that was not saved.', [
                'payment_intent_id' => $intent->id,
                'stripe_account_id' => $options['stripe_account'] ?? null,
                'status' => $current->status,
                'reason' => $reason,
            ]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::critical('Unable to release Stripe payment for an order that was not saved; release it manually.', [
                'payment_intent_id' => $intent->id,
                'stripe_account_id' => $options['stripe_account'] ?? null,
                'reason' => $reason,
                'exception_type' => get_class($exception),
            ]);
        }
    }

    private function withoutIdempotencyKey(array $stripeOptions): array
    {
        unset($stripeOptions['idempotency_key']);

        return $stripeOptions;
    }

    /**
     * Continue a PaymentIntent this platform created earlier for the same
     * checkout (after Stripe.js finished 3D Secure). It is read in the same
     * account context as the new attempt, so an intent owned by another
     * account is "not found" rather than silently reused.
     *
     * @param array{amount:int, currency:string, paymentMethodId:string, storeId:int|string} $expected
     */
    public function resumePaymentIntent(string $paymentIntentId, array $expected, array $stripeOptions): PaymentIntent
    {
        $this->requireConnectedAccount($stripeOptions);
        $mismatch = 'This payment does not match the current checkout. Start the payment again.';

        try {
            $intent = PaymentIntent::retrieve($paymentIntentId, $stripeOptions);
        } catch (InvalidRequestException $exception) {
            if (($exception->getError()->code ?? null) === 'resource_missing') {
                throw new \App\Exceptions\StripePaymentIntentMismatchException($mismatch);
            }

            throw $exception;
        }

        $paymentMethod = is_string($intent->payment_method)
            ? $intent->payment_method
            : ($intent->payment_method->id ?? null);
        $intentStore = $intent->metadata['store_id'] ?? null;

        if ((int) $intent->amount !== (int) $expected['amount']
            || strtolower((string) $intent->currency) !== strtolower((string) $expected['currency'])
            || $paymentMethod !== $expected['paymentMethodId']
            || $intentStore === null
            || (string) $intentStore !== (string) $expected['storeId']) {
            // Read on this checkout's account: the caller may need to release it.
            throw \App\Exceptions\StripePaymentIntentMismatchException::forIntent($mismatch, $intent);
        }

        // Manual confirmation: after the customer completes the next
        // action, the server confirms the intent to authorize/charge it.
        if ($intent->status === 'requires_confirmation') {
            $intent = $intent->confirm([], $stripeOptions);
        }

        return $intent;
    }

    private function requireConnectedAccount(array $stripeOptions): void
    {
        // Legacy platform mode: the PaymentMethod and PaymentIntent must both
        // belong to the platform account, so a connected-account context is
        // never mixed in.
        if (!StripeConnectAccountResolver::connectEnabled()) {
            if (!empty($stripeOptions['stripe_account'])) {
                throw new RuntimeException('A connected Stripe account cannot be used while Stripe Connect is disabled.');
            }

            return;
        }

        // Connect mode: always the currency's connected account, never the
        // platform account as a fallback.
        if (empty($stripeOptions['stripe_account'])) {
            throw new RuntimeException('A connected Stripe account is required for this payment operation.');
        }
    }
}
