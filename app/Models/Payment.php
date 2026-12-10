<?php

namespace App\Models;

use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Payment extends Model
{
    use HasFactory;
    protected $connection = 'tenant';
    protected $fillable = [
        'order_id',
        'stripe_session_id',
        'payment_status',
        'amount',
        'discountAmount',
        'risk_score',
        'risk_level',
        'stripe_account_id',
        'stripe_livemode',
        'stripe_currency',
        'stripe_checkout_session_id',
        'presentment_currency',
        'presentment_amount',
        // Non-gateway payments (dashboard manual payment): method code and
        // the staff description. Null for Stripe payments.
        'payment_method',
        'description',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    protected $casts = ['stripe_livemode' => 'boolean'];
}
