<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One change of a gift certificate's balance or status. */
class GiftCertificateEntry extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'gift_certificate_id', 'event', 'amount', 'balance_after', 'note', 'created_by', 'order_id'];

    public function certificate()
    {
        return $this->belongsTo(GiftCertificate::class, 'gift_certificate_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
