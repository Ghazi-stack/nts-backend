<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A product and quantity of a shipment (none: the shipment is the whole order). */
class ShipmentItem extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['shipment_id', 'store_id', 'order_id', 'product_id', 'quantity'];

    protected $casts = ['quantity' => 'integer', 'product_id' => 'integer'];

    public function shipment()
    {
        return $this->belongsTo(Shipment::class);
    }
}
