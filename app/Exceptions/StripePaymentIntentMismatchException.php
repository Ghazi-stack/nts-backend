<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A resubmitted PaymentIntent does not belong to this checkout (other
 * account, store, amount, currency or PaymentMethod). Safe to show.
 */
class StripePaymentIntentMismatchException extends RuntimeException
{
}
