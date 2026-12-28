<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductOptionValue extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['option_id', 'label', 'is_default', 'sort_order', 'settings'];

    protected $casts = ['option_id' => 'integer', 'is_default' => 'boolean', 'sort_order' => 'integer', 'settings' => 'array'];
}
