<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Support\CatalogFeatures;
use Illuminate\Support\Facades\DB;

/**
 * The products behind a cart or order line. A line points to a products row:
 * a catalog product, a variant, or a product/variant with chosen modifiers.
 */
class SellableItems
{
    /**
     * The catalog product of each id: coupons, bulk pricing, reviews and
     * reports count a product's variants together.
     *
     * @return array<int, int> id => catalog product id
     */
    public static function roots(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $roots = array_combine($ids, $ids);
        if ($ids !== [] && CatalogFeatures::ready()) {
            $parents = DB::connection('tenant')->table('products')->whereIn('id', $ids)
                ->whereIn('item_type', Product::SELLABLE_TYPES)->whereNotNull('parent_id')->pluck('parent_id', 'id');
            foreach ($parents as $id => $parentId) {
                $roots[(int) $id] = (int) $parentId;
            }
        }

        return $roots;
    }

    /** A catalog product's own row and every row its variants and configured items are sold through. */
    public static function family(int $catalogId): array
    {
        if (!CatalogFeatures::ready()) {
            return [$catalogId];
        }

        return DB::connection('tenant')->table('products')->where('parent_id', $catalogId)
            ->whereIn('item_type', Product::SELLABLE_TYPES)->pluck('id')->map(fn ($id) => (int) $id)->prepend($catalogId)->all();
    }

    /** The product or variant a configured row was made from; other rows are their own source. */
    public static function source(Product $product): Product
    {
        if ($product->getAttribute('item_type') !== Product::ITEM_TYPE_CONFIGURED) {
            return $product;
        }
        if (!$product->relationLoaded('sourceProduct')) {
            $sourceId = $product->configuration?->source_product_id;
            $product->setRelation('sourceProduct', $sourceId ? Product::query()->find($sourceId) : null);
        }

        return $product->getRelation('sourceProduct') ?? $product;
    }

    /** The row whose stock is counted: the variant's, or its product's when stock is tracked for the product as a whole. */
    public static function stockSource(Product $product): Product
    {
        $source = self::source($product);
        if ($source->getAttribute('item_type') !== Product::ITEM_TYPE_VARIANT) {
            return $source;
        }
        if (!$source->relationLoaded('stockProduct')) {
            $parent = Product::query()->find($source->parent_id);
            $source->setRelation('stockProduct', $parent && $parent->inventory_tracking !== 'variant' ? $parent : null);
        }

        return $source->getRelation('stockProduct') ?? $source;
    }

    /** Pick list products whose own stock goes down with this line. @return Product[] */
    public static function linkedStock(Product $product): array
    {
        if ($product->getAttribute('item_type') !== Product::ITEM_TYPE_CONFIGURED) {
            return [];
        }
        $ids = collect($product->configuration?->selections)->where('adjustsInventory', true)->pluck('pickedProductId')->filter()->all();

        // The same product picked in two lists is taken twice.
        $products = $ids === [] ? collect() : Product::query()->where('store_id', $product->store_id)->whereIn('id', $ids)->get()->keyBy('id');

        return array_values(array_filter(array_map(fn ($id) => $products->get((int) $id), $ids)));
    }

    /**
     * What was chosen, for carts, orders, invoices and exports.
     *
     * @return array<int, array{kind: string, name: string, value: string}>
     */
    public static function choices(Product $product): array
    {
        if (!$product->isSellableRow() || !CatalogFeatures::ready()) {
            return [];
        }
        $choices = app(VariantCatalog::class)->variantChoices(self::source($product));
        foreach ($product->getAttribute('item_type') === Product::ITEM_TYPE_CONFIGURED ? $product->configuration?->selections ?? [] : [] as $selection) {
            $choices[] = array_filter([
                'kind' => 'modifier', 'name' => $selection['name'], 'value' => $selection['label'],
                'type' => $selection['type'], 'filePath' => $selection['filePath'] ?? null,
            ], fn ($value) => $value !== null);
        }

        return $choices;
    }

    /**
     * Why these products cannot be ordered as they are: a product with options
     * or required modifiers is bought through the row those choices give.
     *
     * @return array{productId: int, message: string}|null
     */
    public static function orderProblem(int $storeId, array $productIds): ?array
    {
        if (!CatalogFeatures::ready()) {
            return null;
        }
        $products = Product::query()->where('store_id', $storeId)->whereIn('id', array_map('intval', $productIds))
            ->get(['id', 'store_id', 'name', 'parent_id', 'item_type', 'has_options', 'allow_purchase', 'purchasability_status']);
        foreach ($products as $product) {
            if ($product->isSellableRow() && !$product->allow_purchase && strtolower((string) $product->purchasability_status) === 'notavailable') {
                return ['productId' => (int) $product->id, 'message' => "{$product->name} is not available for purchase."];
            }
            $missing = app(ProductSelections::class)->missingFor($product);
            if ($missing !== []) {
                return ['productId' => (int) $product->id, 'message' => "Please choose {$product->name}: " . implode(', ', $missing) . '.'];
            }
        }

        return null;
    }
}
