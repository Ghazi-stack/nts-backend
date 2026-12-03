<?php

namespace App\Models;

use App\Models\User;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class BillingInformation extends Model
{
    use HasFactory;
    protected $connection = 'tenant';
    protected $fillable = [
        'store_id',
        'customer_id',
        'user_id',
        'first_name',
        'last_name',
        'company_name',
        'email',
        'phone',
        'address_line_1',
        'address_line_2',
        'city',
        'state',
        'zip',
        'country',
        'payment_method',
        'shipping_method',
        'shipping_data',
    ];

    protected $casts = [
        'shipping_data' => 'array',
    ];
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function user()
    {
        // ECOMAPI-12: user_id is a tenant shopper ID. Never resolve it against
        // central users (on api/dashboard/* the User model defaults to central).
        $user = (new User())->setConnection('tenant');

        return $this->newBelongsTo($user->newQuery(), $this, 'user_id', $user->getKeyName(), 'user');
    }
}
