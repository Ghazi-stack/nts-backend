<?php

namespace App\Models;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;

class BulkInquiry extends Model
{
   protected $connection = 'tenant';
      protected $fillable = [
        'store_id',
        'email',
        'full_name',
        'phone',
        'comments',
        'quantity',
        'sku',
    ];
     public function store()
     {
        // store_id is the operational store ID (stores.legacy_store_id), as in Order::store().
        return $this->belongsTo(Store::class, 'store_id', 'legacy_store_id');
     }
}
