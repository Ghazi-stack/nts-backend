<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ManualDiscount extends Model
{
    protected $table = 'manual_discounts';
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'user_id',
        'customer_id',
        'order_id',
        'product_id',
        'discount_amount',
        'total_amount',
    ];

    protected $casts = [
        'discount_amount' => \App\Casts\MoneyDecimal::class,
        'total_amount'    => \App\Casts\MoneyDecimal::class,
    ];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function user()
    {
        // ECOMAPI-12: user_id is a tenant shopper ID. Never resolve it against
        // central users (on api/dashboard/* the User model defaults to central).
        $user = (new User())->setConnection('tenant');

        return $this->newBelongsTo($user->newQuery(), $this, 'user_id', $user->getKeyName(), 'user');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
