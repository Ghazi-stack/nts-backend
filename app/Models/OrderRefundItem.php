<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderRefundItem extends Model
{
    public const TYPE_PRODUCT = 'PRODUCT';
    public const TYPE_SHIPPING = 'SHIPPING';
    public const TYPE_HANDLING = 'HANDLING';
    public const TYPE_ORDER = 'ORDER';

    public const TYPES = [self::TYPE_PRODUCT, self::TYPE_SHIPPING, self::TYPE_HANDLING, self::TYPE_ORDER];

    protected $connection = 'tenant';

    protected $fillable = [
        'order_refund_id',
        'store_id',
        'order_id',
        'item_type',
        'order_item_id',
        'product_id',
        'quantity',
        'amount',
        'returned_to_stock',
    ];

    protected $casts = [
        'amount'            => 'decimal:6',
        'quantity'          => 'integer',
        'returned_to_stock' => 'boolean',
    ];

    public function refund()
    {
        return $this->belongsTo(OrderRefund::class, 'order_refund_id');
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }
}
