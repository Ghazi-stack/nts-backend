<?php

namespace App\Services\Shipping;

/**
 * A shipping method action refused by a zone rule (free shipping singleton,
 * duplication not supported, last method of a required type). The code is
 * the HTTP status: 422 for rule violations, 404 when the record is gone.
 */
class ShippingMethodRuleException extends \RuntimeException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->getCode() === 404 ? 404 : 422;
    }
}
