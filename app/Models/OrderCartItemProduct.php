<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderCartItemProduct extends Model
{
    protected $table = 'order_cart_item_products';

    protected $connection = 'tenant';
    protected $fillable = [
        'order_id',
        'user_id',
        'product_id',
        'cart_id',
        'price',
        'qty',
    ];

    protected $casts = [
        'price' => \App\Casts\MoneyDecimal::class,
        'qty'   => 'integer',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function user()
    {
        // ECOMAPI-12: user_id is a tenant shopper ID. Never resolve it against
        // central users (on api/dashboard/* the User model defaults to central).
        $user = (new User())->setConnection('tenant');

        return $this->newBelongsTo($user->newQuery(), $this, 'user_id', $user->getKeyName(), 'user');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function cart()
    {
        return $this->belongsTo(Cart::class);
    }
}
