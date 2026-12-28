<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderRefund extends Model
{
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'order_id',
        'return_request_id',
        'user_id',
        'reason',
        'total_amount',
        'total_tax',
        'uses_merchant_override',
        'returned_to_stock',
        'currency_code',
    ];

    protected $casts = [
        'total_amount'           => 'decimal:6',
        'total_tax'              => 'decimal:6',
        'uses_merchant_override' => 'boolean',
        'returned_to_stock'      => 'boolean',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function items()
    {
        return $this->hasMany(OrderRefundItem::class);
    }

    public function payments()
    {
        return $this->hasMany(OrderRefundPayment::class);
    }

    public function returnRequest()
    {
        return $this->belongsTo(ReturnRequest::class);
    }
}
