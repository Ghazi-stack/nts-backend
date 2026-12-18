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

    /**
     * Address columns that are NOT NULL in the table but optional in the
     * address: the state is not needed for every country (DE, GB, PK...),
     * and some countries have no postal code (HK, AE...). Laravel turns an
     * empty request value into null, which the column rejects, so a missing
     * value is stored as an empty string instead. No schema change.
     */
    private const OPTIONAL_ADDRESS_COLUMNS = ['country', 'state', 'city', 'zip'];

    protected static function booted(): void
    {
        static::saving(function (self $rate) {
            foreach (self::OPTIONAL_ADDRESS_COLUMNS as $column) {
                if ($rate->getAttribute($column) === null) {
                    $rate->setAttribute($column, '');
                }
            }
        });
    }
}
