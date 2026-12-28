<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A promotion an order was placed with. */
class OrderPromotion extends Model
{
    protected $connection = 'tenant';

    protected $guarded = ['id'];
}
