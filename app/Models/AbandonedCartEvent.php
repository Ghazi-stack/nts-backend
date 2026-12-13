<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One cart abandonment, for the store's abandoned / converted cart alerts
 * (Settings > Miscellaneous). See AbandonedCartStoreAlerts.
 */
class AbandonedCartEvent extends Model
{
    protected $connection = 'tenant';

    protected $table = 'abandoned_cart_events';

    protected $fillable = [
        'store_id',
        'shopper_key',
        'user_id',
        'session_id',
        'email',
        'cart_activity_at',
        'item_count',
        'subtotal',
        'notified_at',
        'converted_order_id',
        'converted_at',
    ];

    protected $casts = [
        'cart_activity_at' => 'datetime',
        'notified_at'      => 'datetime',
        'converted_at'     => 'datetime',
    ];
}
