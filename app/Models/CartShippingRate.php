<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartShippingRate extends Model
{
    protected $connection = 'tenant';
    protected $fillable = [
        'store_id',
        'user_id',
        'session_id',
        'quote_token',
        'cart_ids',
        // shipping_methods.id the rate was chosen from (the method_id that
        // order-calculate expects). Null for rows saved before it existed.
        'shipping_method_id',
        'country',
        'state',
        'city',
        'zip',
        'service_type', // ← new
        'method_type',
        'total_charge',  // in `currency` (the selected/display currency)
        'currency',
        'charge_total',  // quoted amount in `charge_currency`
        'charge_currency',
        // Zone handling fee included in total_charge (in `currency`) and the
        // zone's "show separately" setting, from the server quote.
        'handling_fee',
        'show_handling_fee_separately',
    ];

    protected $casts = [
        'cart_ids'     => 'array',
        'shipping_method_id' => 'integer',
        'total_charge' => 'float',
        'charge_total' => 'float',
        'handling_fee' => 'float',
        'show_handling_fee_separately' => 'boolean',
    ];
}
