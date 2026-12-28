<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductContent;
use App\Models\ProductExtra;
use App\Models\ProductIdentifier;
use App\Models\ProductImage;
use App\Models\ProductSeo;
use App\Models\UrlSetting;
use App\Support\ProductImportFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Writes one row of a mapped product import (the BigCommerce-style import
 * wizard) to the store's tenant database.
 *
 * - A row is matched to an existing product by SKU, then by product name
 *   (case-insensitive, as names are compared in BigCommerce).
 * - A match is updated only with "Overwrite existing products"; otherwise
 *   the row is skipped. Without a match a new product is created.
 * - Only mapped fields are written to an existing product. A blank cell
 *   keeps the current value with "Ignore blank values", and clears it
 *   without. New products get the usual defaults for anything not given.
 * - Variant rows (Item Type "SKU" or "Rule") are skipped: the platform has
 *   no variants yet.
 */
class ProductImportRowWriter
{
    /** BigCommerce's product name limit. */
    private const MAX_NAME_LENGTH = 250;
    /** BigCommerce's SKU limit (and the column's). */
    private const MAX_SKU_LENGTH = 255;

    private array $cells = [];
    private array $brandCache = [];
    private UrlSetting|false|null $urlSetting = false;

    /**
     * @param  array{fieldMap: array<string, int|array<int, int>|null>, overwriteExisting?: bool, ignoreBlankValues?: bool, detectCategories?: bool, categoryId?: int|null, deleteExistingImages?: bool}  $options
     * @param  callable(string): int  $resolveCategory  category path ("A/B/C") => category ID, created when missing
     * @param  ?string  $importMark  marks the written products as this import's (ProductLastImport)
     */
    public function __construct(
        private int $storeId,
        private ?int $legacyStoreId,
        private ?string $storeHash,
        private array $options,
        private $resolveCategory,
        private ?string $importMark = null,
    ) {
    }

    /**
     * @param  array<int, mixed>  $cells  column index => cell value
     * @param  bool  $writtenBefore  this import already wrote this row (a retried chunk)
     * @return array{outcome: string, action: ?string, error: ?string, warnings: array<int, string>}
     */
    public function write(array $cells, bool $writtenBefore = false): array
    {
        $this->cells = $cells;

        $itemType = $this->raw('itemType');
        if ($itemType !== null && in_array(strtolower($itemType), ['sku', 'rule'], true)) {
            return $this->result('skipped', null, 'Variant rows (Item Type "' . $itemType . '") are not supported yet.');
        }

        $sku = $this->normalizeSku($this->raw('productCodeSku'));
        $name = $this->raw('productName');
        $name = $name === '' ? null : $name;

        if ($sku === null && $name === null) {
            return $this->result('skipped', null, 'The row has no product name and no SKU.');
        }

        // BigCommerce's limits; longer values would fail in the database.
        if ($name !== null && mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return $this->result('failed', null, sprintf('Product Name can be at most %d characters (%d given).', self::MAX_NAME_LENGTH, mb_strlen($name)));
        }
        if ($sku !== null && mb_strlen($sku) > self::MAX_SKU_LENGTH) {
            return $this->result('failed', null, sprintf('Product Code/SKU can be at most %d characters (%d given).', self::MAX_SKU_LENGTH, mb_strlen($sku)));
        }

        try {
            [$product, $matchedBy] = $this->match($sku, $name);
        } catch (ProductImportRowError $e) {
            return $this->result('failed', null, $e->getMessage());
        }

        if ($product && !$this->option('overwriteExisting') && !$writtenBefore) {
            return $this->result('skipped', null, sprintf(
                'A product with this %s already exists. Turn on "Overwrite existing products" to update it.',
                $matchedBy === 'sku' ? 'SKU' : 'name'
            ));
        }

        if (!$product && $name === null) {
            return $this->result('failed', null, 'Product Name is required to create a new product.');
        }

        $isNew = $product === null;

        try {
            $product = DB::connection('tenant')->transaction(
                fn () => $this->saveProduct($product, $sku, $name)
            );
        } catch (ProductImportRowError $e) {
            return $this->result('failed', null, $e->getMessage());
        }

        $warnings = $this->saveImages($product, $isNew);

        return $this->result('imported', $isNew ? 'created' : 'updated', null, $warnings);
    }

    // ------------------------------------------------------------ matching

    /** @return array{0: ?Product, 1: ?string} the product and what matched it (sku, name) */
    private function match(?string $sku, ?string $name): array
    {
        if ($sku !== null) {
            $product = Product::catalog()->where('store_id', $this->storeId)->where('sku', $sku)->first();
            if ($product) {
                return [$product, 'sku'];
            }
            if (\App\Support\CatalogFeatures::ready()
                && isset(app(\App\Services\Catalog\VariantCatalog::class)->skus((int) $this->storeId)[mb_strtolower($sku)])) {
                throw new ProductImportRowError('The SKU "' . Str::limit($sku, 80) . '" belongs to a variant. Change variants with Import SKUs.');
            }
        }

        if ($name !== null) {
            $matches = Product::catalog()->where('store_id', $this->storeId)->where('name', $name)->limit(2)->get();
            if ($matches->count() > 1) {
                throw new ProductImportRowError('More than one product is named "' . Str::limit($name, 80) . '". Add the SKU to the row to choose one.');
            }
            if ($matches->count() === 1) {
                return [$matches->first(), 'name'];
            }
        }

        return [null, null];
    }

    // ------------------------------------------------------------- product

    private function saveProduct(?Product $product, ?string $sku, ?string $name): Product
    {
        $isNew = $product === null;
        $product ??= new Product(['store_id' => $this->storeId]);
        $attributes = [];

        if ($name !== null) {
            $attributes['name'] = $name;
        }
        if ($isNew) {
            $attributes['slug'] = Str::slug($name) . '-' . Str::random(6);
        }
        // A product matched by name takes the row's SKU (it may change the SKU).
        if ($sku !== null) {
            $attributes['sku'] = $sku;
        } elseif ($this->mapped('productCodeSku') && !$this->option('ignoreBlankValues', true) && !$isNew) {
            $attributes['sku'] = null;
        }

        $this->put($attributes, 'price', 'price', $isNew, fn ($v) => $this->money($v, 'Price') ?? 0, 0);
        $this->put($attributes, 'sale_price', 'salePrice', $isNew, fn ($v) => $this->money($v, 'Sale Price') ?? 0, 0);
        $this->put($attributes, 'cost_price', 'costPrice', $isNew, fn ($v) => $this->money($v, 'Cost Price') ?? 0, 0);
        $this->put($attributes, 'retail_price', 'retailPrice', $isNew, fn ($v) => $this->money($v, 'Retail Price') ?? 0, 0);
        $this->put($attributes, 'msrp', 'retailPrice', $isNew, fn ($v) => $this->money($v, 'Retail Price') ?? 0, 0);
        $this->put($attributes, 'fixed_shipping_cost', 'fixedShippingCost', $isNew, fn ($v) => $this->money($v, 'Fixed Shipping Cost') ?? 0, 0);
        $this->put($attributes, 'current_stock', 'currentStockLevel', $isNew, fn ($v) => $this->integer($v, 'Current Stock Level') ?? 0, 0);
        $this->put($attributes, 'low_stock', 'lowStockLevel', $isNew, fn ($v) => $this->integer($v, 'Low Stock Level') ?? 0, 0);
        if (StockPolicy::ready()) {
            $this->put($attributes, 'backorder_message_id', 'backorderMessageId', $isNew, fn ($v) => $this->backorderMessageId($v));
        }
        $this->put($attributes, 'sort_order', 'sortOrder', $isNew, fn ($v) => $this->integer($v, 'Sort Order') ?? 0, 0);
        $this->put($attributes, 'min_purchase_quantity', 'minimumPurchaseQuantity', $isNew, fn ($v) => $this->integer($v, 'Minimum Purchase Quantity'));
        $this->put($attributes, 'max_purchase_quantity', 'maximumPurchaseQuantity', $isNew, fn ($v) => $this->integer($v, 'Maximum Purchase Quantity'));
        $this->put($attributes, 'track_inventory', 'trackInventory', $isNew, fn ($v) => $this->tracksInventory($v), false);
        $this->put($attributes, 'visible_on_storefront', 'productVisible', $isNew, fn ($v) => $v === null ? true : $this->yes($v), true);
        $this->put($attributes, 'free_shipping', 'freeShipping', $isNew, fn ($v) => $v !== null && $this->yes($v), false);
        $this->put($attributes, 'show_condition', 'showProductCondition', $isNew, fn ($v) => $v !== null && $this->yes($v));
        $this->put($attributes, 'stop_processing_rules', 'stopProcessingRules', $isNew, fn ($v) => $v !== null && $this->yes($v));
        $this->put($attributes, 'condition', 'productCondition', $isNew, fn ($v) => $v);
        $this->put($attributes, 'product_type', 'productType', $isNew, fn ($v) => $this->productType($v), 'physical');
        // A file cannot turn a product into one of the application's own rows.
        $this->put($attributes, 'item_type', 'itemType', $isNew, fn ($v) => in_array(strtolower((string) $v), [Product::ITEM_TYPE_CUSTOM, ...Product::SELLABLE_TYPES], true) ? 'Product' : $v);
        $this->put($attributes, 'tax_class', 'productTaxClass', $isNew, fn ($v) => $v);
        $this->put($attributes, 'tax_provider_code', 'taxProviderTaxCode', $isNew, fn ($v) => $v);
        $this->put($attributes, 'search_keywords', 'searchKeywords', $isNew, fn ($v) => $v);
        $this->put($attributes, 'option_set', 'optionSet', $isNew, fn ($v) => $v);
        $this->put($attributes, 'option_set_align', 'optionSetAlign', $isNew, fn ($v) => $v);
        $this->put($attributes, 'custom_fields', 'productCustomFields', $isNew, fn ($v) => $this->customFields($v), []);

        // "Allow Purchases?" sets both the flag and the purchasability status.
        $this->put($attributes, 'allow_purchase', 'allowPurchases', $isNew, fn ($v) => $v === null ? true : $this->yes($v), true);
        if (array_key_exists('allow_purchase', $attributes)) {
            $isPreOrder = strtolower((string) $product?->purchasability_status) === 'preorder';
            $attributes['purchasability_status'] = $attributes['allow_purchase'] ? ($isPreOrder ? $product->purchasability_status : 'available') : 'notAvailable';
        }

        $dimensions = [];
        foreach (['weight' => 'productWeight', 'width' => 'productWidth', 'height' => 'productHeight', 'depth' => 'productDepth'] as $key => $field) {
            $this->put($dimensions, $key, $field, $isNew, fn ($v) => $this->money($v, 'Product ' . ucfirst($key)) ?? 0, 0);
        }
        if ($dimensions !== []) {
            $current = is_array($product->dimensions) ? $product->dimensions : (json_decode((string) $product->dimensions, true) ?: []);
            $attributes['dimensions'] = array_merge(['weight' => 0, 'width' => 0, 'height' => 0, 'depth' => 0], $current, $dimensions);
        }

        $brandName = null;
        if ($this->mapped('brandName')) {
            $brandName = $this->raw('brandName');
            if ($brandName !== '') {
                $attributes['brand_id'] = $this->brandId($brandName);
            } elseif (!$isNew && !$this->option('ignoreBlankValues', true)) {
                $attributes['brand_id'] = null;
            }
        }

        $categoryIds = $this->categoryIds($isNew);
        // The first category is the product's main one. A fixed import
        // category (categories not detected) only adds to existing products.
        if ($categoryIds !== null && ($isNew || $this->option('detectCategories', true) || !$product->category_id)) {
            $attributes['category_id'] = $categoryIds[0];
        }

        $product->fill($attributes);
        ProductLastImport::mark($product, $this->importMark);
        $product->save();

        if ($categoryIds !== null) {
            if ($this->option('detectCategories', true)) {
                // The row's categories replace the product's (Overwrite).
                $product->categories()->sync($categoryIds);
            } else {
                $product->categories()->syncWithoutDetaching($categoryIds);
            }
        }

        $this->saveRelated($product, $isNew, $brandName);

        return $product;
    }

    /**
     * @return array<int, int>|null  null: categories are left as they are
     */
    private function categoryIds(bool $isNew): ?array
    {
        if (!$this->option('detectCategories', true)) {
            $categoryId = (int) ($this->options['categoryId'] ?? 0);

            return $categoryId > 0 ? [$categoryId] : null;
        }

        $paths = [];
        if ($this->mapped('category')) {
            foreach ($this->rawList('category') as $value) {
                foreach ($this->categoryPaths($value) as $path) {
                    $paths[] = $path;
                }
            }
        }

        if ($paths === []) {
            // A new product without categories goes to "Uncategorized",
            // as it always has here; an existing one keeps its categories.
            return $isNew ? [($this->resolveCategory)('')] : null;
        }

        return array_values(array_unique(array_map(fn ($path) => (int) ($this->resolveCategory)($path), $paths)));
    }

    /**
     * BigCommerce: "Shop All;Kitchen/Pans" (";" between categories, "/"
     * between levels). Bulk Edit: "Category Name: Pans, Category Path:
     * Kitchen/Pans|Category Name: ...".
     *
     * @return array<int, string>
     */
    private function categoryPaths(string $value): array
    {
        if (stripos($value, 'Category Path:') !== false) {
            $paths = [];
            foreach (explode('|', $value) as $part) {
                if (preg_match('/Category Path:\s*(.+)$/i', trim($part), $m)) {
                    $paths[] = trim($m[1]);
                }
            }

            return array_values(array_filter($paths, fn ($path) => trim($path, " /") !== ''));
        }

        return array_values(array_filter(array_map('trim', explode(';', $value)), fn ($path) => trim($path, " /") !== ''));
    }

    private function brandId(string $name): int
    {
        $key = mb_strtolower($name);
        if (!isset($this->brandCache[$key])) {
            $brand = Brand::where('store_id', $this->storeId)->where('name', $name)->first()
                ?? Brand::create(['store_id' => $this->storeId, 'name' => $name]);
            $this->brandCache[$key] = (int) $brand->id;
        }

        return $this->brandCache[$key];
    }

    private function saveRelated(Product $product, bool $isNew, ?string $brandName): void
    {
        $extra = [];
        $this->put($extra, 'retail_price', 'retailPrice', $isNew, fn ($v) => $this->money($v, 'Retail Price') ?? 0, 0);
        $this->put($extra, 'distributor_name', 'distributorName', $isNew, fn ($v) => $v ?? '', '');
        $this->put($extra, 'distributor_sku', 'distributorSku', $isNew, fn ($v) => $v ?? '', '');
        $this->put($extra, 'event_date_required', 'eventDateRequired', $isNew, fn ($v) => $v !== null && $this->yes($v), false);
        $this->put($extra, 'gps_gender', 'gpsGender', $isNew, fn ($v) => $v ?? '', '');
        $this->put($extra, 'gps_age_group', 'gpsAgeGroup', $isNew, fn ($v) => $v ?? '', '');
        $this->put($extra, 'gps_enabled', 'gpsEnabled', $isNew, fn ($v) => $v !== null && $this->yes($v), false);
        $this->put($extra, 'myob_asset_acct', 'myobAssetAcct', $isNew, fn ($v) => $v ?? '', '');
        $this->put($extra, 'myob_income_acct', 'myobIncomeAcct', $isNew, fn ($v) => $v ?? '', '');
        $this->put($extra, 'myob_expense_acct', 'myobExpenseAcct', $isNew, fn ($v) => $v ?? '', '');
        $this->saveRelation(ProductExtra::class, $product, $isNew, $extra);

        $content = [];
        $this->put($content, 'description', 'productDescription', $isNew, fn ($v) => $v ?? '', '');
        $this->put($content, 'warranty', 'productWarranty', $isNew, fn ($v) => $v ?? '', '');
        $this->put($content, 'availability_text', 'availability', $isNew, fn ($v) => $v ?? '', '');
        if ($isNew) {
            $content['template_layout'] = 'default';
        }
        $this->saveRelation(ProductContent::class, $product, $isNew, $content);

        $identifiers = [];
        $this->put($identifiers, 'mpn', 'manufacturerPartNumber', $isNew, fn ($v) => $v ?? '', '');
        $this->put($identifiers, 'upc', 'productUpcEan', $isNew, fn ($v) => $v ?? '', '');
        $this->put($identifiers, 'gtin', 'globalTradeItemNumber', $isNew, fn ($v) => $v ?? '', '');
        $this->put($identifiers, 'bpn', 'binPickingNumber', $isNew, fn ($v) => $v ?? '', '');
        $this->saveRelation(ProductIdentifier::class, $product, $isNew, $identifiers);

        $seo = [];
        $this->put($seo, 'page_title', 'pageTitle', $isNew, fn ($v) => $v ?? '', $product->name);
        $this->put($seo, 'meta_description', 'metaDescription', $isNew, fn ($v) => $v ?? '', '');
        $this->put($seo, 'meta_keywords', 'metaKeywords', $isNew, fn ($v) => $v ?? '', '');
        $this->put($seo, 'redirect_old_url', 'redirectOldUrl', $isNew, fn ($v) => $v !== null && $this->yes($v), false);
        $url = $this->raw('productUrl');
        if ($url !== null && $url !== '') {
            $seo['product_url'] = '/' . ltrim((string) (parse_url($url, PHP_URL_PATH) ?? $url), '/');
        } elseif ($isNew) {
            $seo['product_url'] = $this->productUrl($product, $brandName ?? '');
        }
        $this->saveRelation(ProductSeo::class, $product, $isNew, $seo);
    }

    /** One-per-product rows (extra, content, identifiers, SEO): only the given columns change. */
    private function saveRelation(string $model, Product $product, bool $isNew, array $attributes): void
    {
        // A product created by this row has no related rows yet: skip the lookup.
        $keys = ['product_id' => $product->id, 'store_id' => $this->storeId];
        $row = $isNew ? new $model($keys) : $model::firstOrNew($keys);
        if ($attributes === [] && $row->exists) {
            return;
        }
        $row->fill($attributes);
        $row->save();
    }

    /** The URL a new product gets: the store's custom product URL format, else "/{name}". */
    private function productUrl(Product $product, string $brandName): string
    {
        $cleanName = str_replace(['.', '/', '\\', ',', '(', ')', '&', '+', '#', '@', '!', '?', ';', ':', "'", '"'], '-', (string) $product->name);
        $title = Str::slug($cleanName);

        if ($this->urlSetting === false) {
            $this->urlSetting = UrlSetting::where('store_id', $this->storeId)->where('entity_type', 'product')->first();
        }
        if (!$this->urlSetting || !$this->urlSetting->custom_format) {
            return '/' . $title;
        }

        $category = $product->category_id ? Category::find($product->category_id) : null;
        $built = trim(strtr((string) $this->urlSetting->custom_format, [
            '%title%'        => $title,
            '%brand%'        => Str::slug($brandName),
            '%sku%'          => Str::slug((string) $product->sku),
            '%name%'         => $title,
            '%product_name%' => $title,
            '%category%'     => Str::slug($category->name ?? ''),
            '%id%'           => (string) $product->id,
            '%slug%'         => (string) $product->slug,
            '%price%'        => (string) $product->price,
            '%mpn%'          => Str::slug((string) $this->raw('manufacturerPartNumber')),
            '%upc%'          => Str::slug((string) $this->raw('productUpcEan')),
        ]), '/');

        return $built !== '' ? '/' . $built : '/' . $title;
    }

    // -------------------------------------------------------------- images

    /** @return array<int, string> warnings; an image problem never fails the row */
    private function saveImages(Product $product, bool $isNew): array
    {
        $images = $this->imageSpecs();
        if ($images === []) {
            return [];
        }

        $warnings = [];
        if (!$isNew && $this->option('overwriteExisting') && $this->option('deleteExistingImages')) {
            $this->deleteImages($product);
        }

        $saved = [];
        foreach ($images as $image) {
            try {
                $row = $this->saveImage($product, $image);
                if ($row) {
                    $saved[] = [$row, $image['thumbnail']];
                } else {
                    $warnings[] = 'Image "' . Str::limit($image['source'], 120) . '" could not be read.';
                }
            } catch (\Throwable $e) {
                if (\App\Imports\ProductImport::isConnectionFailure($e)) {
                    throw $e;
                }
                Log::warning('Product import image failed', ['product_id' => $product->id, 'error' => $e->getMessage()]);
                $warnings[] = 'Image "' . Str::limit($image['source'], 120) . '" could not be saved.';
            }
        }

        $thumbnail = collect($saved)->first(fn ($pair) => $pair[1] === true)[0] ?? null;
        $hasPrimary = ProductImage::where('product_id', $product->id)->where('store_id', $this->storeId)->where('is_primary', 1)->exists();
        if (!$thumbnail && !$hasPrimary && $saved !== []) {
            $thumbnail = $saved[0][0];
        }
        if ($thumbnail) {
            ProductImage::where('product_id', $product->id)->where('store_id', $this->storeId)
                ->where('id', '!=', $thumbnail->id)->where('is_primary', 1)->update(['is_primary' => 0]);
            $thumbnail->forceFill(['is_primary' => 1])->save();
        }

        return $warnings;
    }

    /**
     * The row's images in "Product Image Sort" order: numbered image columns
     * and the Bulk Edit "Images" column.
     *
     * @return array<int, array{source: string, description: ?string, thumbnail: ?bool, sort: float}>
     */
    private function imageSpecs(): array
    {
        $numbers = [];
        foreach (array_keys($this->options['fieldMap'] ?? []) as $field) {
            if (($image = ProductImportFields::imageField($field)) !== null) {
                $numbers[$image[1]] = true;
            }
        }
        ksort($numbers);

        $images = [];
        foreach (array_keys($numbers) as $number) {
            $url = $this->raw('productImageUrl' . $number);
            $file = $this->raw('productImageFile' . $number);
            $source = $url !== null && $url !== '' ? $url : $file;
            if ($source === null || $source === '') {
                continue;
            }
            $thumbnail = $this->raw('productImageIsThumbnail' . $number);
            $sort = $this->raw('productImageSort' . $number);
            $description = $this->raw('productImageDescription' . $number);
            $images[] = [
                'source'      => $source,
                'description' => $description === '' ? null : $description,
                'thumbnail'   => $thumbnail === null || $thumbnail === '' ? null : $this->yes($thumbnail),
                'sort'        => is_numeric($sort) ? (float) $sort : (float) $number,
            ];
        }

        $composite = $this->raw('productImages');
        if ($composite !== null && $composite !== '') {
            foreach (explode('|', $composite) as $position => $part) {
                $url = preg_match('/Product Image URL:\s*([^,|]+)/i', $part, $m) ? trim($m[1]) : '';
                $file = preg_match('/Product Image File:\s*([^,|]+)/i', $part, $m) ? trim($m[1]) : '';
                $source = $url !== '' ? $url : ($file !== '' ? $file : trim($part));
                if ($source !== '') {
                    $images[] = ['source' => $source, 'description' => null, 'thumbnail' => $position === 0 ? true : null, 'sort' => 1000 + $position];
                }
            }
        }

        usort($images, fn ($a, $b) => $a['sort'] <=> $b['sort']);

        return $images;
    }

    private function saveImage(Product $product, array $image): ?ProductImage
    {
        $source = $image['source'];

        // Already this product's image (e.g. a re-imported export): keep it.
        $existing = ProductImage::where('product_id', $product->id)->where('store_id', $this->storeId)
            ->where(fn ($q) => $q->where('path', $source)->orWhere('url', $source))->first();
        if ($existing) {
            if ($image['description'] !== null) {
                $existing->forceFill(['description' => $image['description']])->save();
            }

            return $existing;
        }

        if (!$this->legacyStoreId) {
            throw new \RuntimeException('Product image upload requires the central registry legacy_store_id.');
        }

        $fetcher = app(SafeImageFetcher::class);
        if (filter_var($source, FILTER_VALIDATE_URL)) {
            $fetched = $fetcher->fetch($source, 20, 2);
            if ($fetched === null) {
                return null;
            }
            $body = $fetched['body'];
            $contentType = $fetched['contentType'] ?: 'image/jpeg';
            $extension = SafeImageFetcher::extensionFor(pathinfo((string) parse_url($source, PHP_URL_PATH), PATHINFO_EXTENSION), $contentType);
        } else {
            $localPath = $fetcher->localImagePath($source);
            if ($localPath === null) {
                return null;
            }
            $body = (string) file_get_contents($localPath);
            $contentType = mime_content_type($localPath) ?: 'image/jpeg';
            $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION)) ?: 'jpg';
        }

        // The same source always gets the same key: importing it again
        // updates that image instead of adding a copy.
        $key = app(StoreScopedMedia::class)->put(
            $body,
            'product_images',
            $this->legacyStoreId,
            (int) $product->id,
            'import-' . substr(sha1($source), 0, 24) . '.' . $extension,
            ['ContentType' => $contentType]
        );

        $row = ProductImage::firstOrNew(['product_id' => $product->id, 'store_id' => $this->storeId, 'path' => $key]);
        $row->fill(['url' => $key, 'alt_text' => $product->name]);
        if ($image['description'] !== null) {
            $row->forceFill(['description' => $image['description']]);
        }
        $row->save();

        return $row;
    }

    /** "Delete existing images": the product's images go before the row's are added. */
    private function deleteImages(Product $product): void
    {
        $pending = [];
        foreach (ProductImage::where('product_id', $product->id)->where('store_id', $this->storeId)->get(['id', 'path', 'url']) as $image) {
            $pending[] = $image->path;
            $pending[] = $image->url;
        }
        if ($pending === []) {
            return;
        }

        ProductImage::where('product_id', $product->id)->where('store_id', $this->storeId)->delete();
        app(ProductMediaCleanup::class)->queue($pending, $this->legacyStoreId, $this->storeHash, [
            'product_id' => (int) $product->id,
            'store_id'   => $this->storeId,
            'source'     => 'product_import_delete_existing_images',
        ]);
    }

    // -------------------------------------------------------------- values

    private function mapped(string $field): bool
    {
        $index = $this->options['fieldMap'][$field] ?? null;

        return $index !== null && $index !== [] && ProductImportFields::isSupported($field);
    }

    /** The trimmed cell for a field: null when unmapped, '' when blank. */
    private function raw(string $field): ?string
    {
        if (!$this->mapped($field)) {
            return null;
        }
        $values = $this->rawList($field);

        return implode(';', array_filter($values, fn ($v) => $v !== ''));
    }

    /** @return array<int, string> one value per mapped column */
    private function rawList(string $field): array
    {
        $indexes = $this->options['fieldMap'][$field] ?? null;
        $values = [];
        foreach ((array) $indexes as $index) {
            $values[] = $this->text($this->cells[(int) $index] ?? null);
        }

        return $values;
    }

    private function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // An exported cell protected against running as a formula ("'=1+1").
        return \App\Support\CsvSafe::import(trim((string) $value));
    }

    /**
     * Sets $attributes[$column] from a field. Unmapped: only a new product
     * gets $default. Blank: kept with "Ignore blank values" (a new product
     * gets $default), else cleared with $cast(null).
     */
    private function put(array &$attributes, string $column, string $field, bool $isNew, callable $cast, mixed $default = null): void
    {
        $hasDefault = func_num_args() >= 6;
        if (!$this->mapped($field)) {
            if ($isNew && $hasDefault) {
                $attributes[$column] = $default;
            }

            return;
        }

        $value = $this->raw($field);
        if ($value === '') {
            if ($isNew) {
                if ($hasDefault) {
                    $attributes[$column] = $default;
                }
            } elseif (!$this->option('ignoreBlankValues', true)) {
                $attributes[$column] = $cast(null);
            }

            return;
        }

        $attributes[$column] = $cast($value);
    }

    private function option(string $name, bool $default = false): bool
    {
        return (bool) ($this->options[$name] ?? $default);
    }

    /** Prices, costs and dimensions: a number that is not negative, as in BigCommerce. */
    private function money(?string $value, string $label): ?float
    {
        $number = $this->number($value, $label);
        if ($number !== null && $number < 0) {
            throw new ProductImportRowError($label . ' cannot be negative ("' . Str::limit((string) $value, 40) . '" given).');
        }

        return $number;
    }

    private function number(?string $value, string $label): ?float
    {
        if ($value === null) {
            return null;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $value));
        if ($clean === '' || !is_numeric($clean)) {
            throw new ProductImportRowError($label . ' must be a number ("' . Str::limit($value, 40) . '" given).');
        }

        return round((float) $clean, 4);
    }

    /** Stock levels, quantities and sort order: whole numbers, sign kept as before. */
    private function integer(?string $value, string $label): ?int
    {
        $number = $this->number($value, $label);

        return $number === null ? null : (int) round($number);
    }

    private function backorderMessageId(?string $value): ?int
    {
        $id = $this->integer($value, 'Backorder Message ID');
        if ($id !== null && !in_array($id, ProductInventoryFields::messageIds($this->storeId), true)) {
            throw new ProductImportRowError('Backorder Message ID ' . $id . ' does not exist in Inventory settings.');
        }

        return $id;
    }

    private function yes(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['y', 'yes', '1', 'true', 'on'], true);
    }

    /** BigCommerce: "none", "by product", "by option"; also Y/N. */
    private function tracksInventory(?string $value): bool
    {
        if ($value === null) {
            return false;
        }
        $value = strtolower(trim($value));

        return !in_array($value, ['', 'none', 'n', 'no', '0', 'false', 'off'], true);
    }

    /** BigCommerce: P (physical) or D (digital). */
    private function productType(?string $value): string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, ['d', 'digital', 'download'], true) ? 'digital' : 'physical';
    }

    /**
     * BigCommerce: "Name=Value;Name2=Value2" (or JSON). Stored as the product
     * form stores them: a list of {name, value}, which the storefront reads.
     *
     * @return array<int, array{name: string, value: string}>
     */
    private function customFields(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        $pairs = [];
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            foreach ($decoded as $key => $item) {
                if (is_array($item)) {
                    // [{"name": "Color", "value": "Red"}]
                    $pairs[] = [(string) ($item['name'] ?? ''), $item['value'] ?? ''];
                } else {
                    // {"Color": "Red"}
                    $pairs[] = [(string) $key, $item];
                }
            }
        } else {
            foreach (explode(';', $value) as $pair) {
                if (str_contains($pair, '=')) {
                    $pairs[] = explode('=', $pair, 2);
                }
            }
        }

        $fields = [];
        foreach ($pairs as [$name, $fieldValue]) {
            $name = trim((string) $name);
            if ($name !== '' && is_scalar($fieldValue)) {
                $fields[] = ['name' => $name, 'value' => trim((string) $fieldValue)];
            }
        }

        return $fields;
    }

    private function normalizeSku(?string $sku): ?string
    {
        if ($sku === null) {
            return null;
        }
        $sku = trim((string) preg_replace('/[\x00-\x1F\x7F\xA0\x{200B}-\x{200D}\x{FEFF}]/u', '', $sku));

        // Same as the original import: SKUs are stored upper case.
        return $sku !== '' ? strtoupper($sku) : null;
    }

    private function result(string $outcome, ?string $action, ?string $error, array $warnings = []): array
    {
        return ['outcome' => $outcome, 'action' => $action, 'error' => $error, 'warnings' => $warnings];
    }
}
