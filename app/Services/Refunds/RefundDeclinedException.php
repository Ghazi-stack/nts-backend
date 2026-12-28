<?php

namespace App\Services\Refunds;

use RuntimeException;

/** The payment provider refused the refund; nothing was recorded. */
class RefundDeclinedException extends RuntimeException
{
}
