<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceList extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function assignments()
    {
        return $this->hasMany(PriceListAssignment::class)->orderBy('customer_group')->orderBy('priority');
    }

    public function records()
    {
        return $this->hasMany(PriceListRecord::class);
    }
}
