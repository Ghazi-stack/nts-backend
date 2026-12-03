<?php

namespace App\Models;

use App\Models\User;
use App\Models\Brand;
use App\Models\Store;
use App\Models\Review;
use App\Models\Category;
use App\Models\Condition;
use App\Models\ProductSeo;
use App\Models\ProductExtra;
use App\Models\ProductImage;
use App\Models\ProductSearch;
use App\Models\ProductContent;
use App\Models\ProductAttribute;
use App\Models\ProductIdentifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Product extends Model
{
    use HasFactory;
    use \App\Models\Concerns\BumpsProductCache;

    protected static function booted(): void
    {
        // The tenant schema has NO foreign key from product_images to
        // products (only an index), so nothing removes a deleted product's
        // image rows. Left behind, they keep "referencing" the S3 objects and
        // DeleteStoreMediaObject correctly refuses to delete referenced
        // objects: the images were never cleaned up. The product's image rows
        // are therefore removed here, in the same transaction as the product,
        // and cleanup of their objects is queued after commit (nothing on
        // rollback). Products have no soft deletes: deletion is permanent.
        static::deleting(function (Product $product): void {
            $pending = [];
            foreach ($product->images()->get(['id', 'path', 'url']) as $image) {
                $pending[] = $image->getAttribute('path');
                $pending[] = $image->getAttribute('url');
            }
            $product->setRelation('_pending_product_media_cleanup', $pending);
        });

        static::deleted(function (Product $product): void {
            $pending = $product->getRelation('_pending_product_media_cleanup') ?? [];
            $product->unsetRelation('_pending_product_media_cleanup');

            // Query delete: no per-image events (cleanup is queued once below).
            ProductImage::query()->where('product_id', $product->getKey())->delete();

            app(\App\Services\ProductMediaCleanup::class)->queue(
                $pending,
                function_exists('current_legacy_store_id') ? current_legacy_store_id() : null,
                function_exists('current_store_hash') ? current_store_hash() : null,
                ['product_id' => (int) $product->getKey(), 'store_id' => $product->getAttribute('store_id'), 'source' => 'product_delete']
            );
        });
    }

    protected $connection = 'tenant';
    
    protected $fillable = [
        'name',
        'slug',
        'sku',
        'price',
        'brand_id',
        'category_id',
        'dimensions',
        'track_inventory',
        'current_stock',
        'low_stock',
        'is_featured',
        'show_condition',
        'show_shipping',
        'sort_order',
        'search_keywords',
        'visible_on_storefront',
        'custom_fields',
        'free_shipping',
        'price',
        'product_type',
        'option_set',
        'option_set_align',
        'cost_price',
        'sale_price',
        'fixed_shipping_cost',
        'allow_purchase',
        'stop_processing_rules',
        'tax_class',
        'tax_provider_code',
        'tax_code',
        'discount_type',
        'bulk_pricing_tiers',
        'item_type',
        'store_id',
        'msrp',
        'call_pricing',
        'call_Pricing_Label',
        'call_Pricing_Phone',
        'purchasability_status',
        'min_purchase_quantity',
        'max_purchase_quantity',
        'related_products_enabled',
        'related_products',
        'condition_id',
        'quantity',
        'sold_count',
        'object_type',
        'use_product_name',
        'graph_description',
        'use_thumbnail',
        'dont_use',
        'manage_customs',
        'hs_codes',
        'commodity_description',
        'country_of_origin',
        'condition',
        'faq',
        'is_redirect',
        'parent_id',
        'is_duplicate'
    ];

    protected $casts = [
        'custom_fields' => 'array',
        'bulk_pricing_tiers' => 'array',
        'visible_on_storefront' => 'boolean',
        'call_pricing' => 'boolean',
        'is_featured' => 'boolean',
        'track_inventory' => 'boolean',
        'show_condition' => 'boolean',
        'show_shipping' => 'boolean',
        'is_redirect' => 'boolean',
        'is_duplicate' => 'boolean',
        'allow_purchase' => 'boolean',
        'stop_processing_rules' => 'boolean',
        'free_shipping' => 'boolean',
        'dimensions' => 'array',
        // 'msrp' => 'decimal:2',
        'related_products_enabled' => 'boolean',
        'min_purchase_quantity' => 'integer',
        'max_purchase_quantity' => 'integer',
        'hs_codes' => 'array',
        'use_product_name' => 'boolean',
        'graph_description' => 'boolean',
        'use_thumbnail' => 'boolean',
        'dont_use' => 'boolean',
        'manage_customs' => 'boolean',
    ];

    // Relationships
    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class, 'category_product');
    }

    public function parentProduct()
    {
        return $this->belongsTo(Product::class, 'parent_id');
    }

    public function duplicateProducts()
    {
        return $this->hasMany(Product::class, 'parent_id');
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class);
    }

    public function content()
    {
        return $this->hasOne(ProductContent::class);
    }

    public function identifiers()
    {
        return $this->hasOne(ProductIdentifier::class);
    }

    public function seo()
    {
        return $this->hasOne(ProductSeo::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
    public function categoriesForCurrentStore()
    {
        return $this->belongsToMany(Category::class, 'category_product', 'product_id', 'category_id')
            ->where('categories.store_id', current_store_id());
    }

    public function searchStats()
    {
        return $this->hasOne(ProductSearch::class, 'product_id')->where('store_id', current_store_id());
    }
    public function reviews()
    {
        return $this->hasMany(Review::class)
            ->where('approved', 1); // only approved reviews
    }
    public function extra()
    {
        return $this->hasOne(ProductExtra::class, 'product_id');
    }
}
