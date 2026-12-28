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
        static::addGlobalScope(new \App\Models\Scopes\CatalogRowsScope());

        // A variant's row repeats its product's fields: keep both in line.
        static::updated(function (Product $product): void {
            if ($product->getAttribute('has_options') && !$product->isSellableRow()) {
                app(\App\Services\Catalog\VariantCatalog::class)->productChanged($product);
            }
        });
        static::deleting(function (Product $product): void {
            if (!$product->isSellableRow() && \App\Support\CatalogFeatures::ready()) {
                app(\App\Services\Catalog\VariantCatalog::class)->productDeleted($product);
            }
        });

        // The tenant schema has NO foreign key from product_images to
        // products (only an index), so nothing removes a deleted product's
        // image rows. Left behind, they keep "referencing" the S3 objects and
        // DeleteStoreMediaObject correctly refuses to delete referenced
        // objects: the images were never cleaned up. The product's image rows
        // are therefore removed here, in the same transaction as the product,
        // and cleanup of their objects is queued after commit (nothing on
        // rollback). Products have no soft deletes: deletion is permanent.
        static::deleting(function (Product $product): void {
            // A variant shows its product's photos: they are not its own.
            if ($product->isSellableRow()) {
                return;
            }
            $pending = [];
            foreach ($product->images()->get(['id', 'path', 'url']) as $image) {
                $pending[] = $image->getAttribute('path');
                $pending[] = $image->getAttribute('url');
            }
            $product->setRelation('_pending_product_media_cleanup', $pending);
        });

        static::deleted(function (Product $product): void {
            if ($product->isSellableRow()) {
                return;
            }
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

    /** item_type of a one-off product made for a dashboard order ("Add custom product"). */
    public const ITEM_TYPE_CUSTOM = 'custom';

    /** item_type of the rows variants and configured items are sold through (parent_id: their catalog product). */
    public const ITEM_TYPE_VARIANT = 'variant';
    public const ITEM_TYPE_CONFIGURED = 'configured';
    public const SELLABLE_TYPES = [self::ITEM_TYPE_VARIANT, self::ITEM_TYPE_CONFIGURED];

    public const STATUS_PRE_ORDER = 'preOrder';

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
        'safety_stock',
        'backorder_limit',
        'qty_backordered',
        'backorder_message_id',
        'inventory_available',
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
        'is_duplicate',
        'has_options',
        'inventory_tracking',
        'related_product_ids',
        'release_date',
        'pre_order_message',
        'remove_pre_order_on_release',
    ];

    /** Internal: read by the "Last imported" view (ProductLastImport). */
    protected $hidden = ['last_imported_at'];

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
        'has_options' => 'boolean',
        'related_product_ids' => 'array',
        'release_date' => 'date:Y-m-d',
        'remove_pre_order_on_release' => 'boolean',
    ];

    public function isCustomItem(): bool
    {
        return $this->item_type === self::ITEM_TYPE_CUSTOM;
    }

    /** The store's catalog: without one-off products made for an order. */
    public function scopeCatalog($query)
    {
        return $query->where(fn ($match) => $match->whereNull($this->qualifyColumn('item_type'))
            ->orWhere($this->qualifyColumn('item_type'), '!=', self::ITEM_TYPE_CUSTOM));
    }

    /** A row a variant or configured item is sold through, not a product page. */
    public function isSellableRow(): bool
    {
        return in_array($this->getAttribute('item_type'), self::SELLABLE_TYPES, true);
    }

    /**
     * A store's SKUs are unique in the database. Rows with the SKU of another
     * one (chosen modifiers, a removed variant of an old order) are stored
     * with a mark and their id behind it, which nobody sees.
     */
    public function getSkuAttribute($sku)
    {
        return is_string($sku) ? preg_replace('/~~\w+$/', '', $sku) : $sku;
    }

    public static function sharedSku(?string $sku, string $mark): ?string
    {
        return $sku === null || $sku === '' ? null : mb_substr($sku, 0, 255 - strlen($mark) - 2) . '~~' . $mark;
    }

    /** A variant's own slug is only a key: links go to its product's page. */
    public function getPageSlugAttribute(): ?string
    {
        if (!$this->isSellableRow()) {
            return $this->getAttribute('slug');
        }
        if (!$this->relationLoaded('catalogProduct')) {
            $this->setRelation('catalogProduct', static::query()->find($this->getAttribute('parent_id'), ['id', 'slug']));
        }

        return $this->getRelation('catalogProduct')?->getAttribute('slug');
    }

    /** The product whose page, photos, categories and reviews this row shows: itself, or a variant's product. */
    public function getCatalogIdAttribute(): ?int
    {
        $id = $this->isSellableRow() ? $this->getAttribute('parent_id') : $this->getKey();

        return $id === null ? null : (int) $id;
    }

    /** catalog_id is computed: in SQL (whereHas, withCount) only catalog rows are asked, by id. */
    public function qualifyColumn($column)
    {
        return parent::qualifyColumn($column === 'catalog_id' ? 'id' : $column);
    }

    /** Product pages only: a variant is changed through its product. */
    public function scopeCatalogRows($query)
    {
        if (!\App\Support\CatalogFeatures::ready()) {
            return $query;
        }

        return $query->where(fn ($match) => $match->whereNull($this->qualifyColumn('item_type'))->orWhereNotIn($this->qualifyColumn('item_type'), self::SELLABLE_TYPES));
    }

    /** In a keyword search: products with a variant of this SKU match too. */
    public function scopeOrHasVariantSku($query, string $keyword)
    {
        if (!\App\Support\CatalogFeatures::ready()) {
            return $query;
        }

        return $query->orWhereIn($this->qualifyColumn('id'), fn ($variants) => $variants->select('variant_rows.parent_id')->from('products as variant_rows')
            ->where('variant_rows.item_type', self::ITEM_TYPE_VARIANT)->where('variant_rows.sku', 'like', "%{$keyword}%"));
    }

    /** Catalog products and their variants (Edit inventory, lookups by SKU). */
    public function scopeWithVariants($query)
    {
        return $query->withoutGlobalScope(\App\Models\Scopes\CatalogRowsScope::class)
            ->where(fn ($match) => $match->whereNull($this->qualifyColumn('item_type'))
                ->orWhere($this->qualifyColumn('item_type'), '!=', self::ITEM_TYPE_CONFIGURED));
    }

    /** What a variant's row is made of (null for other rows). */
    public function variant()
    {
        return $this->hasOne(ProductVariant::class, 'sellable_product_id');
    }

    /** The chosen modifiers of a configured row (null for other rows). */
    public function configuration()
    {
        return $this->hasOne(ProductConfiguration::class, 'sellable_product_id');
    }

    // Relationships
    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class, 'category_product', 'product_id', 'category_id', 'catalog_id');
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
        return $this->hasMany(ProductImage::class, 'product_id', 'catalog_id');
    }

    public function content()
    {
        return $this->hasOne(ProductContent::class, 'product_id', 'catalog_id');
    }

    public function identifiers()
    {
        return $this->hasOne(ProductIdentifier::class);
    }

    public function seo()
    {
        return $this->hasOne(ProductSeo::class, 'product_id', 'catalog_id');
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
    public function categoriesForCurrentStore()
    {
        return $this->belongsToMany(Category::class, 'category_product', 'product_id', 'category_id', 'catalog_id')
            ->where('categories.store_id', current_store_id());
    }

    public function searchStats()
    {
        return $this->hasOne(ProductSearch::class, 'product_id')->where('store_id', current_store_id());
    }
    public function reviews()
    {
        return $this->hasMany(Review::class, 'product_id', 'catalog_id')
            ->where('approved', 1); // only approved reviews
    }
    public function extra()
    {
        return $this->hasOne(ProductExtra::class, 'product_id');
    }
}
