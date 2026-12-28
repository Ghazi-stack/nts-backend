<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerWishlistItem extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['wishlist_id', 'product_id'];

    public function wishlist()
    {
        return $this->belongsTo(CustomerWishlist::class, 'wishlist_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
