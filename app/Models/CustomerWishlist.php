<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A customer's named wish list; public ones open by their share token. */
class CustomerWishlist extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'user_id', 'name', 'is_public'];

    protected $casts = ['is_public' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(function (self $wishlist): void {
            $wishlist->share_token = $wishlist->share_token ?: (string) Str::uuid();
        });
    }

    public function items()
    {
        return $this->hasMany(CustomerWishlistItem::class, 'wishlist_id');
    }

    /** Items whose product a shopper can still open. */
    public function visibleItems()
    {
        return $this->items()->whereHas('product', function ($query) {
            $query->where('visible_on_storefront', 1);
            // And inside the shopper's customer group category access.
            \App\Services\Catalog\CategoryAccess::applyToProducts($query);
        });
    }
}
