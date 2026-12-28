<?php

namespace App\Services\Refunds;

use App\Models\Payment;
use App\Services\StripeConnectAccountResolver;
use App\Services\StripeCurrencyConnectionResolver;
use RuntimeException;

/**
 * Partial and full Stripe refunds for the BigCommerce-style refund flow.
 *
 * The Stripe account is resolved exactly like the existing full-order
 * refund (OrderController::refund): a legacy platform payment, a payment
 * made by the former sandbox platform fallback, or a payment on the
 * store's connected account for the order currency.
 */
class StripeRefundGateway
{
    /**
     * Configure the Stripe API key for the payment's account and return the
     * request options (connected account, if any).
     *
     * @throws RuntimeException when the account cannot be resolved
     */
    public function accountOptions(Payment $payment): array
    {
        if (empty($payment->stripe_account_id) && !StripeConnectAccountResolver::connectEnabled()) {
            return app(StripeConnectAccountResolver::class)->platformOptions();
        }

        if (StripeConnectAccountResolver::isSandboxPlatformPayment($payment)) {
            return app(StripeConnectAccountResolver::class)->sandboxPlatformOptions();
        }

        $connection = app(StripeCurrencyConnectionResolver::class)->resolveForPayment($payment);
        if (!$connection) {
            throw new RuntimeException('Original Stripe account could not be resolved.');
        }

        $platformSecret = config("services.stripe.connect.{$connection['environment']}.secret");
        if (!$platformSecret) {
            throw new RuntimeException('Stripe platform configuration is unavailable.');
        }
        \Stripe\Stripe::setApiKey($platformSecret);

        return ['stripe_account' => $connection['stripeAccountId']];
    }

    /**
     * Refund $minorAmount (Stripe minor units) of a captured payment.
     *
     * @return string the Stripe refund ID
     * @throws \Throwable Stripe errors (card declined, already refunded ...)
     */
    public function refund(Payment $payment, int $minorAmount, string $idempotencyKey, array $metadata = []): string
    {
        $options = $this->accountOptions($payment);

        $refund = \Stripe\Refund::create(
            [
                'payment_intent' => $payment->stripe_session_id,
                'amount'         => $minorAmount,
                'metadata'       => $metadata,
            ],
            $options + ['idempotency_key' => $idempotencyKey]
        );

        if (in_array($refund->status ?? null, ['failed', 'canceled'], true)) {
            throw new RuntimeException('Stripe declined the refund: ' . ($refund->failure_reason ?? $refund->status));
        }

        return (string) $refund->id;
    }

    /**
     * Release an authorization that was never captured (Stripe cannot refund
     * an uncaptured PaymentIntent).
     *
     * @return string the PaymentIntent ID
     */
    public function void(Payment $payment, string $idempotencyKey): string
    {
        $options = $this->accountOptions($payment);

        $intent = \Stripe\PaymentIntent::retrieve($payment->stripe_session_id, $options ?: null);
        if ($intent->status !== 'requires_capture') {
            throw new RuntimeException('The payment is no longer an open authorization (Stripe status: ' . $intent->status . ').');
        }
        $intent->cancel([], $options + ['idempotency_key' => $idempotencyKey]);

        return (string) $intent->id;
    }
}
