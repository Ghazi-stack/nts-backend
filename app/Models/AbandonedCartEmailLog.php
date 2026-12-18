<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One abandoned cart saver email for one abandonment of one shopper's cart. */
class AbandonedCartEmailLog extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    /** Not sent: the cart changed, the template was disabled, or the store has no URL. */
    public const STATUS_SKIPPED = 'skipped';

    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'template_id',
        'shopper_key',
        'user_id',
        'session_id',
        'email',
        'cart_activity_at',
        'status',
        'token_hash',
        'coupon_code',
        'sent_at',
        'clicked_at',
        'error',
    ];

    protected $casts = [
        'template_id'      => 'integer',
        'user_id'          => 'integer',
        'cart_activity_at' => 'datetime',
        'sent_at'          => 'datetime',
        'clicked_at'       => 'datetime',
    ];
}
