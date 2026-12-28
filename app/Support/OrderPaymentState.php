<?php

namespace App\Support;

use App\Models\Order;

/** What the payment of an order allows, and its status as BigCommerce names it. */
final class OrderPaymentState
{
    private const LABELS = [
        'authorized'         => 'Authorized',
        'completed'          => 'Captured',
        'cancelled'          => 'Void',
        'expired'            => 'Expired',
        'refunded'           => 'Refunded',
        'partially_refunded' => 'Partially refunded',
        'failed'             => 'Declined',
        'pending'            => 'Pending',
    ];

    public static function label(?string $status): ?string
    {
        return $status === null || $status === '' ? null
            : (self::LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status)));
    }

    /** A card authorization still open: the only payment that can be captured or voided. */
    public static function isOpenAuthorization(Order $order): bool
    {
        $payment = $order->payment;

        return !$order->is_draft && $payment
            && str_starts_with((string) $payment->stripe_session_id, 'pi_')
            && $payment->payment_status === 'authorized';
    }
}
