<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The store has no usable Stripe account for the transaction currency
 * (not connected, disabled, or the account cannot charge in it). The
 * message is safe to show to shoppers and staff.
 */
class StripeAccountUnavailableException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
