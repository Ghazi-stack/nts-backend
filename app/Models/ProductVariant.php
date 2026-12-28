<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One combination of option values, sold through its own products row. */
class ProductVariant extends Model
{
    /** Columns that replace the product's own value when they are set. */
    public const OVERRIDES = ['price', 'sale_price', 'msrp', 'cost_price', 'weight', 'width', 'height', 'depth'];

    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'product_id', 'sellable_product_id', 'combination', 'option_value_ids', 'is_purchasable', 'image_id', ...self::OVERRIDES];

    protected $casts = [
        'option_value_ids' => 'array', 'is_purchasable' => 'boolean', 'image_id' => 'integer',
        'product_id' => 'integer', 'sellable_product_id' => 'integer',
        'price' => 'float', 'sale_price' => 'float', 'msrp' => 'float', 'cost_price' => 'float',
        'weight' => 'float', 'width' => 'float', 'height' => 'float', 'depth' => 'float',
    ];

    public function sellable()
    {
        return $this->belongsTo(Product::class, 'sellable_product_id');
    }

    public function image()
    {
        return $this->belongsTo(ProductImage::class, 'image_id');
    }
}
