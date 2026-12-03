<?php

namespace App\Models;

use App\Models\User;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Model;

class ReturnRequest extends Model
{
    protected $connection = 'tenant';
     protected $fillable = [
        'store_id',
        'order_id',
        'user_id',
        'reason',
        'returnAction',
        'comments',
        'status',
        'is_submit',
    ];

    public function order() {
        return $this->belongsTo(Order::class);
    }

    public function orderItem() {
        return $this->belongsTo(OrderItem::class);
    }

    public function user() {
        // ECOMAPI-12: user_id is a tenant shopper ID. Never resolve it against
        // central users (on api/dashboard/* the User model defaults to central).
        $user = (new User())->setConnection('tenant');

        return $this->newBelongsTo($user->newQuery(), $this, 'user_id', $user->getKeyName(), 'user');
    }
    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
