<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReturnRequestItem extends Model
{
    protected $connection = 'tenant';

    protected $fillable = [
        'return_request_id',
        'store_id',
        'order_item_id',
        'product_id',
        'quantity',
        'refunded_quantity',
    ];

    protected $casts = [
        'quantity'          => 'integer',
        'refunded_quantity' => 'integer',
    ];

    public function returnRequest()
    {
        return $this->belongsTo(ReturnRequest::class);
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
