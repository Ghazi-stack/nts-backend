<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A storefront checkout paid through a Stripe Checkout Session (pending until its order exists). */
class StripeCheckoutSession extends Model
{
    public const PENDING = 'pending';
    public const AWAITING_PAYMENT = 'awaiting_payment';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const EXPIRED = 'expired';

    /*
     * payment_release_status of a paid session that can never become an
     * order (amount_mismatch / session_mismatch). The first three are final.
     */
    public const RELEASE_CANCELED = 'canceled';
    public const RELEASE_REFUNDED = 'refunded';
    public const RELEASE_MANUAL_REVIEW = 'manual_review';
    public const RELEASE_NOT_CHARGED = 'not_charged';
    public const RELEASE_PENDING = 'pending_release';
    public const RELEASE_FAILED = 'release_failed';
    public const FINAL_RELEASE_STATUSES = [self::RELEASE_CANCELED, self::RELEASE_REFUNDED, self::RELEASE_MANUAL_REVIEW];

    protected $connection = 'tenant';

    protected $table = 'stripe_checkout_sessions';

    protected $fillable = [
        'store_id',
        'reference',
        'stripe_session_id',
        'stripe_account_id',
        'livemode',
        'currency',
        'amount',
        'capture_method',
        'payload',
        'user_id',
        'cart_session_id',
        'status',
        'failure_reason',
        'payment_intent_id',
        'order_id',
        'presentment_currency',
        'presentment_amount',
        'expires_at',
        'completed_at',
        'payment_release_status',
        'payment_release_reference',
        'payment_release_details',
        'payment_released_at',
    ];

    protected $casts = [
        'livemode' => 'boolean',
        'amount' => 'integer',
        'presentment_amount' => 'integer',
        // Holds the shopper's addresses: encrypted at rest.
        'payload' => 'encrypted:array',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'payment_release_details' => 'array',
        'payment_released_at' => 'datetime',
    ];
}
