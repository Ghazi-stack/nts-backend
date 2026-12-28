<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Settings > Checkout of one store. Read it through CheckoutSettings. */
class CheckoutSetting extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'settings'];

    protected $casts = ['settings' => 'array'];
}
