<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductIdentifier;
use App\Models\ProductImage;
use App\Models\ProductOption;
use App\Models\ProductVariant;
use App\Services\Catalog\OptionPresenter;
use App\Services\Catalog\OptionWriter;
use App\Services\Catalog\ProductSelections;
use App\Services\Catalog\VariantCatalog;
use App\Services\ProductCache;
use App\Services\ProductInventoryFields;
use App\Services\ProductPricing;
use App\Services\StoreLogService;
use App\Support\ApiCase;
use App\Support\CatalogFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Add/Edit product > Variations and Customizations. */
class ProductOptionController extends Controller
{
    public function __construct(private OptionPresenter $presenter, private VariantCatalog $variants)
    {
    }

    /** GET /api/dashboard/products/{productId}/options */
    public function show(int $productId): JsonResponse
    {
        CatalogFeatures::require();

        return $this->respond($this->product($productId));
    }

    /** PUT /api/dashboard/products/{productId}/options {"options": [], "modifiers": [], "inventoryTracking"} */
    public function update(Request $request, int $productId, OptionWriter $writer): JsonResponse
    {
        CatalogFeatures::require();
        $product = $this->product($productId);
        $validated = validator(ApiCase::camelInput($request->all()), [
            'options'           => 'sometimes|array|max:20',
            'modifiers'         => 'sometimes|array|max:50',
            'inventoryTracking' => ['sometimes', Rule::in(['none', 'product', 'variant'])],
        ] + OptionWriter::rules('options.*.', ProductOption::OPTION) + OptionWriter::rules('modifiers.*.', ProductOption::MODIFIER))->validate();

        DB::connection('tenant')->transaction(function () use ($product, $validated, $writer) {
            $this->track($product, $validated['inventoryTracking'] ?? null);
            $writer->saveForProduct($product, $validated['options'] ?? null, $validated['modifiers'] ?? null);
        });
        $this->log($product, 'options');

        return $this->respond($product->refresh(), 'Options saved.');
    }

    /** PUT /api/dashboard/products/{productId}/variants {"variants": [{"id", ...}], "inventoryTracking"}: only the fields sent change. */
    public function updateVariants(Request $request, int $productId): JsonResponse
    {
        CatalogFeatures::require();
        $product = $this->product($productId);
        $amount = 'sometimes|nullable|numeric|min:0|max:999999999';
        $validated = validator(ApiCase::camelInput($request->all()), [
            'inventoryTracking'        => ['sometimes', Rule::in(['none', 'product', 'variant'])],
            'variants'                 => 'sometimes|array|max:' . VariantCatalog::MAX_VARIANTS,
            'variants.*.id'            => 'required|integer|distinct',
            'variants.*.sku'           => 'sometimes|required|string|max:255',
            'variants.*.price'         => $amount, 'variants.*.salePrice' => $amount, 'variants.*.msrp' => $amount, 'variants.*.costPrice' => $amount,
            'variants.*.weight'        => $amount, 'variants.*.width' => $amount, 'variants.*.height' => $amount, 'variants.*.depth' => $amount,
            'variants.*.mpn'           => 'sometimes|nullable|string|max:255', 'variants.*.upc' => 'sometimes|nullable|string|max:255',
            'variants.*.gtin'          => 'sometimes|nullable|string|max:255', 'variants.*.bpn' => 'sometimes|nullable|string|max:255',
            'variants.*.isPurchasable' => 'sometimes|required|boolean',
            'variants.*.imageId'       => 'sometimes|nullable|integer',
            'variants.*.currentStock'  => 'sometimes|required|integer|min:0|max:2147483647',
            'variants.*.lowStock'      => 'sometimes|required|integer|min:0|max:2147483647',
        ] + ProductInventoryFields::rules('variants.*.'))->validate();

        DB::connection('tenant')->transaction(function () use ($product, $validated) {
            $this->track($product, $validated['inventoryTracking'] ?? null);
            $this->saveVariants($product, $validated['variants'] ?? []);
            $this->variants->sync($product);
        });
        $this->log($product, 'variants');

        return $this->respond($product->refresh(), 'Variants saved.');
    }

    /**
     * POST /api/dashboard/products/{productId}/selection {"selections", "variantId", "quantity"}
     * The row to put in a dashboard order: use data.productId as product_id in
     * order-calculate and the order endpoints.
     */
    public function select(Request $request, int $productId, ProductSelections $selections): JsonResponse
    {
        CatalogFeatures::require();
        $validated = $request->validate(['selections' => 'nullable|array|max:70', 'variantId' => 'nullable|integer', 'quantity' => 'nullable|integer|min:1']);
        $row = $selections->resolve($this->product($productId), $validated['selections'] ?? null, $validated['variantId'] ?? null)['product'];

        return response()->json(['status' => true, 'data' => [
            'productId'       => (int) $row->id,
            'name'            => $row->name,
            'sku'             => $row->sku,
            'choices'         => \App\Services\Catalog\SellableItems::choices($row),
            // Store default currency, for this quantity.
            'unitPrice'       => ProductPricing::unitPrice($row, (int) ($validated['quantity'] ?? 1)),
            'weight'          => \App\Services\Shipping\ShippingPackageBuilder::unitWeight($row),
            ...app(\App\Services\StockPolicy::class)->productFields($row),
        ]]);
    }

    /** Shared by the variants grid and the SKU import. */
    public function saveVariants(Product $product, array $rows, string $prefix = 'variants.'): void
    {
        if ($rows === []) {
            return;
        }
        $variants = ProductVariant::query()->with('sellable')->where('product_id', $product->id)->get()->keyBy('id');
        $newSkus = array_filter(array_column($rows, 'sku', 'id'));
        $taken = $newSkus === [] ? [] : $this->variants->skus((int) $product->store_id, $variants->only(array_keys($newSkus))->pluck('sellable_product_id')->all());

        // Two variants may swap SKUs, which are unique in the database.
        foreach ($newSkus === [] ? [] : $variants->only(array_keys($newSkus)) as $variant) {
            DB::connection('tenant')->table('products')->where('id', $variant->sellable_product_id)->update(['sku' => 'changing~~' . $variant->sellable_product_id]);
            $variant->sellable?->setRawAttributes(['sku' => 'changing~~' . $variant->sellable_product_id] + $variant->sellable->getAttributes(), true);
        }

        foreach (array_values($rows) as $index => $input) {
            $variant = $variants->get((int) $input['id']);
            if (!$variant?->sellable) {
                throw ValidationException::withMessages([$prefix . "{$index}.id" => ['This variant does not belong to the product.']]);
            }
            $row = $variant->sellable;
            if (isset($input['sku'])) {
                $sku = trim($input['sku']);
                if (isset($taken[mb_strtolower($sku)])) {
                    throw ValidationException::withMessages([$prefix . "{$index}.sku" => ["The SKU {$sku} is already used."]]);
                }
                $taken[mb_strtolower($sku)] = true;
                $row->sku = $sku;
            }
            if (!empty($input['imageId']) && !ProductImage::query()->where('product_id', $product->id)->whereKey($input['imageId'])->exists()) {
                throw ValidationException::withMessages([$prefix . "{$index}.imageId" => ['Choose one of the product\'s images.']]);
            }

            $variant->fill(ApiCase::toColumns($input, [
                'price' => 'price', 'salePrice' => 'sale_price', 'msrp' => 'msrp', 'costPrice' => 'cost_price',
                'weight' => 'weight', 'width' => 'width', 'height' => 'height', 'depth' => 'depth',
                'isPurchasable' => 'is_purchasable', 'imageId' => 'image_id',
            ]))->save();
            $row->fill(ApiCase::toColumns($input, ['currentStock' => 'current_stock', 'lowStock' => 'low_stock'])
                + ProductInventoryFields::columns($input, (int) $product->store_id, $prefix . "{$index}."))->save();

            $identifiers = ApiCase::toColumns($input, ['mpn' => 'mpn', 'upc' => 'upc', 'gtin' => 'gtin', 'bpn' => 'bpn']);
            if ($identifiers !== []) {
                ProductIdentifier::query()->updateOrCreate(['product_id' => $row->id], ['store_id' => $product->store_id] + $identifiers);
            }
        }
    }

    private function track(Product $product, ?string $tracking): void
    {
        if ($tracking !== null) {
            $product->forceFill([
                'track_inventory'    => $tracking !== 'none',
                'inventory_tracking' => $tracking === 'variant' ? 'variant' : 'product',
            ])->saveQuietly();
            ProductCache::bump($product->store_id);
        }
    }

    private function product(int $productId): Product
    {
        $product = Product::query()->where('store_id', current_store_id())->find($productId);
        if (!$product || $product->isSellableRow() || $product->isCustomItem()) {
            abort(response()->json(['status' => false, 'message' => 'Product not found.'], 404));
        }

        return $product;
    }

    private function log(Product $product, string $what): void
    {
        StoreLogService::staffAction("Product {$product->sku} | {$product->name} {$what} updated ({$product->id})", 'product_update', 'Product', $product->id, null, null, (int) $product->store_id);
    }

    private function respond(Product $product, string $message = 'Options retrieved.'): JsonResponse
    {
        return response()->json(['status' => true, 'message' => $message, 'data' => $this->presenter->dashboard($product)]);
    }
}
