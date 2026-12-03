<?php

namespace App\Models;

use App\Models\Store;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\QueuesStoreMediaCleanup;

class Brand extends Model
{
    use HasFactory;
    use QueuesStoreMediaCleanup;

    protected array $storeMediaAttributes = ['logo' => 'brand_logos'];

    protected $connection = 'tenant';

    protected $fillable = [
        'name',
        'logo',
        'page_title',
        'meta_keywords',
        'meta_description',
        'search_keywords',
        'brand_url',
        'template_layout',
        'store_id'
    ];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class, 'brand_id', 'id');
    }
}
