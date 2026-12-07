<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A resubmitted PaymentIntent does not belong to this checkout (other
 * account, store, amount, currency or PaymentMethod). Safe to show.
 *
 * $intent is set only when the intent was read on this checkout's own
 * account, so the caller can decide whether money it holds must be released.
 */
class StripePaymentIntentMismatchException extends RuntimeException
{
    public ?\Stripe\PaymentIntent $intent = null;

    public static function forIntent(string $message, \Stripe\PaymentIntent $intent): self
    {
        $exception = new self($message);
        $exception->intent = $intent;

        return $exception;
    }
}
