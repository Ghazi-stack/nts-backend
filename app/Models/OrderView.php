<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A saved order list view (BigCommerce "Custom views"): named filters. */
class OrderView extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'name', 'filters', 'sort_by', 'sort_direction', 'created_by'];

    protected $casts = ['filters' => 'array'];
}
