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
    ];

    protected $casts = [
        'livemode' => 'boolean',
        'amount' => 'integer',
        'presentment_amount' => 'integer',
        // Holds the shopper's addresses: encrypted at rest.
        'payload' => 'encrypted:array',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
