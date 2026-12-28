<?php

namespace App\Models;

use App\Models\Order;
use App\Models\Store;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class OrderItem extends Model
{
    use HasFactory;
    protected $connection = 'tenant';
    protected $fillable = [
        'order_id', 
        'product_id', 
        'quantity', 
        'price',
        'store_id', // ✅ Added 'store_id' to fillable attributes
        'quantity_backordered',
        'backorder_message',
        'options',
        'is_pre_order',
        'release_date',
        'pre_order_message',
    ];

    protected $casts = [
        'options'      => 'array',
        'is_pre_order' => 'boolean',
        'release_date' => 'date:Y-m-d',
    ];

    protected static function booted(): void
    {
        // What was chosen and the release date, as they are now: the product
        // can change later, the order must not.
        static::creating(function (OrderItem $item): void {
            if (!\App\Support\CatalogFeatures::ready()) {
                return;
            }
            $product = Product::query()->find($item->product_id);
            if (!$product) {
                return;
            }
            $item->options ??= \App\Services\Catalog\SellableItems::choices($product) ?: null;
            if ($item->is_pre_order === null && \App\Services\Catalog\PreOrders::isPreOrder($product)) {
                $item->is_pre_order = true;
                $item->release_date = $product->release_date;
                $item->pre_order_message = \App\Services\Catalog\PreOrders::message($product);
            }
        });
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
