<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderRefundPayment extends Model
{
    public const PROVIDER_STRIPE = 'stripe';
    public const PROVIDER_STORE_CREDIT = 'storecredit';
    public const PROVIDER_CUSTOM = 'custom';
    /** The order's own offline payment method (bank deposit, cash on delivery, manual payment ...). */
    public const PROVIDER_OFFLINE = 'offline';

    public const PROVIDERS = [self::PROVIDER_STRIPE, self::PROVIDER_STORE_CREDIT, self::PROVIDER_CUSTOM, self::PROVIDER_OFFLINE];

    protected $connection = 'tenant';

    protected $fillable = [
        'order_refund_id',
        'store_id',
        'order_id',
        'provider_id',
        'provider_description',
        'amount',
        'offline',
        'action',
        'is_declined',
        'declined_message',
        'transaction_id',
    ];

    protected $casts = [
        'amount'      => 'decimal:6',
        'offline'     => 'boolean',
        'is_declined' => 'boolean',
    ];

    public function refund()
    {
        return $this->belongsTo(OrderRefund::class, 'order_refund_id');
    }
}
