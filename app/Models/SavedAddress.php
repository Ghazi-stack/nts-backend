<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SavedAddress extends Model
{
    use HasFactory;
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'user_id',
        'order_id',
        'shipping_address',
        'billing_address',
    ];

    protected $casts = [
        'shipping_address' => 'array',
        'billing_address'  => 'array',
    ];

    public function user()
    {
        // ECOMAPI-12: user_id is a tenant shopper ID. Never resolve it against
        // central users (on api/dashboard/* the User model defaults to central).
        $user = (new User())->setConnection('tenant');

        return $this->newBelongsTo($user->newQuery(), $this, 'user_id', $user->getKeyName(), 'user');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
