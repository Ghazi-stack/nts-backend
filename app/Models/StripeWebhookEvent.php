<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tenant ledger of Stripe webhook events already applied to this store. */
class StripeWebhookEvent extends Model
{
    protected $connection = 'tenant';

    protected $table = 'stripe_webhook_events';

    protected $fillable = [
        'store_id',
        'event_id',
        'event_type',
        'stripe_account_id',
        'livemode',
        'source',
        'claim_token',
        'processed_at',
    ];

    protected $casts = [
        'livemode' => 'boolean',
        'processed_at' => 'datetime',
    ];
}
