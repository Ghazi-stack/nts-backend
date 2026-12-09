<?php

namespace App\Support;

use Throwable;

/**
 * A message that is safe to return to a shopper.
 *
 * Shipping and coupon errors (RuntimeException) carry a readable message
 * that is returned as is. A database error is also a RuntimeException
 * (QueryException extends PDOException), but its message contains SQL and
 * data: it is reported to the log and replaced by a short generic message.
 */
final class SafeErrorMessage
{
    public const GENERIC = 'Something went wrong. Please try again or contact support.';

    public static function isInternal(Throwable $e): bool
    {
        return $e instanceof \PDOException;
    }

    public static function for(Throwable $e): string
    {
        if (self::isInternal($e)) {
            report($e);

            return self::GENERIC;
        }

        return $e->getMessage();
    }
}
