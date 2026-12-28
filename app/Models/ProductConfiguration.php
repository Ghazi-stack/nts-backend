<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A product or variant with chosen modifiers, sold through its own products row. */
class ProductConfiguration extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'product_id', 'source_product_id', 'sellable_product_id', 'selection_hash', 'selections'];

    protected $casts = ['selections' => 'array', 'product_id' => 'integer', 'source_product_id' => 'integer', 'sellable_product_id' => 'integer'];
}
