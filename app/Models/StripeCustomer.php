<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A shopper's Stripe Customer on one Stripe account (saved cards). */
class StripeCustomer extends Model
{
    protected $connection = 'tenant';

    protected $table = 'stripe_customers';

    protected $fillable = [
        'store_id',
        'user_id',
        'account_key',
        'livemode',
        'stripe_customer_id',
    ];

    protected $casts = [
        'livemode' => 'boolean',
    ];
}
