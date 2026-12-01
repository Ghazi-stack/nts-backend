<?php

namespace App\Services;

use RuntimeException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;

/** Stripe operations that must share one currency-specific Connect account context. */
class StripeConnectedPaymentService
{
    public function isPaymentMethodAvailable(string $paymentMethodId, array $stripeOptions): bool
    {
        $this->requireConnectedAccount($stripeOptions);

        try {
            PaymentMethod::retrieve($paymentMethodId, $stripeOptions);

            return true;
        } catch (InvalidRequestException $exception) {
            if (($exception->getError()->code ?? null) === 'resource_missing') {
                return false;
            }

            throw $exception;
        }
    }

    public function createPaymentIntent(array $parameters, array $stripeOptions): PaymentIntent
    {
        $this->requireConnectedAccount($stripeOptions);

        return PaymentIntent::create($parameters, $stripeOptions);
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

        if (empty($stripeOptions['stripe_account'])) {
            throw new RuntimeException('A connected Stripe account is required for this payment operation.');
        }
    }
}
