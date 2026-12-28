<?php

namespace App\Models;

use App\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ProductFilter extends Model
{
    use HasFactory;
    protected $connection = 'tenant';
    protected $fillable = [
        'name',
        'type',
        'is_visible',
        'sort_order',
        'store_id', // ✅ Added 'store_id' to fillable attributes
        'category_id',
        'source_name',
        'sort_by',
        'items_to_show',
        'show_product_count',
        'is_collapsed',
        'settings',
    ];

    protected $casts = [
        'is_visible' => 'boolean', 'sort_order' => 'integer', 'items_to_show' => 'integer',
        'show_product_count' => 'boolean', 'is_collapsed' => 'boolean', 'settings' => 'array',
    ];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
