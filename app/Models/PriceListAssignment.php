<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceListAssignment extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'price_list_id', 'customer_group', 'priority'];

    protected $casts = ['priority' => 'integer', 'price_list_id' => 'integer'];
}
