<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceListRecord extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['price_list_id', 'product_id', 'currency_code', 'price', 'sale_price', 'msrp', 'discount_type', 'bulk_pricing_tiers'];

    protected $casts = ['price_list_id' => 'integer', 'product_id' => 'integer', 'price' => 'float', 'sale_price' => 'float', 'msrp' => 'float', 'bulk_pricing_tiers' => 'array'];
}
