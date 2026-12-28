<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductConfiguration;
use App\Models\ProductOption;
use App\Models\ProductVariant;
use App\Services\ProductCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Makes a product's variants from its options and keeps the products row of
 * each variant and configured item in line with the product.
 */
class VariantCatalog
{
    /** BigCommerce's limit. */
    public const MAX_VARIANTS = 600;

    /** Columns a variant always takes from its product. */
    private const INHERITED = [
        'store_id', 'brand_id', 'category_id', 'condition', 'custom_fields', 'show_condition', 'show_shipping', 'free_shipping',
        'fixed_shipping_cost', 'product_type', 'stop_processing_rules', 'tax_class', 'tax_provider_code', 'tax_code',
        'discount_type', 'bulk_pricing_tiers', 'min_purchase_quantity', 'max_purchase_quantity', 'call_pricing',
        'call_Pricing_Label', 'call_Pricing_Phone', 'visible_on_storefront', 'manage_customs', 'commodity_description',
        'country_of_origin', 'hs_codes', 'object_type', 'release_date', 'pre_order_message', 'remove_pre_order_on_release',
    ];

    /** Changes of the product itself that its variants do not show. */
    private const OWN = ['current_stock', 'qty_backordered', 'sold_count', 'updated_at', 'last_imported_at', 'related_product_ids', 'related_products_enabled', 'sort_order', 'is_featured', 'faq'];

    /** @return Collection<int, ProductOption> */
    public function options(int $productId, ?string $kind = null): Collection
    {
        return ProductOption::query()->with(['values', 'sharedOption.values'])->where('product_id', $productId)
            ->when($kind, fn ($query) => $query->where('kind', $kind))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Create the missing combinations, retire those that no longer exist and
     * refresh the rest. Variants that stay keep their SKU, prices and stock.
     */
    public function rebuild(Product $product): void
    {
        $options = $this->options((int) $product->id, ProductOption::OPTION);
        $total = $options->isEmpty() ? 0 : $options->reduce(fn ($count, $option) => $count * $option->availableValues()->count(), 1);
        if ($total > self::MAX_VARIANTS) {
            throw ValidationException::withMessages(['options' => ["These options make {$total} variants; a product can have " . self::MAX_VARIANTS . '.']]);
        }
        $combinations = $this->combinations($options);

        $existing = ProductVariant::query()->where('product_id', $product->id)->get()->keyBy('combination');
        foreach ($existing->diffKeys($combinations) as $variant) {
            $this->retire($variant);
        }
        $takenSkus = null;
        foreach ($combinations as $combination => $values) {
            if ($existing->has($combination)) {
                continue;
            }
            $takenSkus ??= $this->skus((int) $product->store_id);
            $sku = $this->newSku($product, $values, $takenSkus);
            $row = new Product();
            $row->setRawAttributes([
                'item_type' => Product::ITEM_TYPE_VARIANT, 'parent_id' => $product->id, 'sku' => $sku, 'slug' => 'variant-' . Str::uuid(),
                'store_id' => $product->store_id, 'name' => $product->name, 'price' => $product->price, 'current_stock' => 0, 'low_stock' => 0,
            ]);
            $row->save();
            ProductVariant::create([
                'store_id' => $product->store_id, 'product_id' => $product->id, 'sellable_product_id' => $row->id,
                'combination' => $combination, 'option_value_ids' => array_map(fn ($value) => (int) $value->id, $values),
            ]);
        }

        $product->forceFill(['has_options' => ProductOption::query()->where('product_id', $product->id)->exists()])->saveQuietly();
        $this->sync($product);
    }

    /** Copy the product's fields to its variants and configured items. */
    public function sync(Product $product): void
    {
        $product->refresh();
        $labels = $this->valueLabels((int) $product->id);
        $variants = ProductVariant::query()->with('sellable')->where('product_id', $product->id)->get();
        foreach ($variants as $variant) {
            if ($variant->sellable) {
                $this->writeVariantRow($product, $variant, $labels);
            }
        }
        $this->refreshStock($product);
        foreach (ProductConfiguration::query()->where('product_id', $product->id)->get() as $configuration) {
            $this->writeConfiguredRow($configuration);
        }
        ProductCache::bump($product->store_id);
    }

    public function productChanged(Product $product): void
    {
        if (array_diff(array_keys($product->getChanges()), self::OWN) !== []) {
            $this->sync(Product::query()->findOrFail($product->id));
        } elseif ($product->wasChanged('current_stock')) {
            $this->refreshStock($product);
        }
    }

    /** A duplicated product starts with the same options, variants and modifiers; its variants get new SKUs. */
    public function copy(Product $from, Product $to): void
    {
        if (!$from->has_options) {
            return;
        }
        DB::connection('tenant')->transaction(function () use ($from, $to) {
            $valueIds = [];
            foreach ($this->options((int) $from->id) as $option) {
                $copy = $option->replicate()->setRelations([])->fill(['product_id' => $to->id]);
                $copy->save();
                foreach ($option->values as $value) {
                    $newValue = $value->replicate()->fill(['option_id' => $copy->id]);
                    $newValue->save();
                    $valueIds[(int) $value->id] = (int) $newValue->id;
                }
            }
            $to->forceFill(['inventory_tracking' => $from->inventory_tracking])->saveQuietly();
            $this->rebuild($to);
            foreach (ProductVariant::query()->where('product_id', $from->id)->get() as $variant) {
                $ids = array_map(fn ($id) => $valueIds[$id] ?? $id, $variant->option_value_ids);
                sort($ids);
                ProductVariant::query()->where('product_id', $to->id)->where('combination', implode('-', $ids))
                    ->update($variant->only([...ProductVariant::OVERRIDES, 'is_purchasable']));
            }
            $this->sync($to);
        });
    }

    public function productDeleted(Product $product): void
    {
        ProductOption::query()->where('product_id', $product->id)->get()->each->delete();
        DB::connection('tenant')->table('price_list_records')->whereIn('product_id', SellableItems::family((int) $product->id))->delete();
        foreach (ProductVariant::query()->where('product_id', $product->id)->get() as $variant) {
            $this->retire($variant);
        }
        foreach (ProductConfiguration::query()->where('product_id', $product->id)->get() as $configuration) {
            $this->retireRow((int) $configuration->sellable_product_id);
            $configuration->delete();
        }
    }

    /**
     * The products row of a product or variant with these modifiers; the same
     * choices always give the same row.
     *
     * @param array<int, array> $selections ProductSelections::read()
     */
    public function configured(Product $source, array $selections): Product
    {
        $keys = array_map(fn ($selection) => [$selection['optionId'], $selection['valueId'] ?? $selection['value']], $selections);
        sort($keys);
        $hash = hash('sha256', json_encode($keys));

        return DB::connection('tenant')->transaction(function () use ($source, $selections, $hash) {
            // One shopper at a time makes a new row for this product.
            Product::query()->whereKey($source->id)->lockForUpdate()->value('id');
            $configuration = ProductConfiguration::query()->where('source_product_id', $source->id)->where('selection_hash', $hash)->first();
            if (!$configuration) {
                $row = new Product();
                $row->setRawAttributes([
                    'item_type' => Product::ITEM_TYPE_CONFIGURED, 'parent_id' => $source->catalog_id, 'sku' => Product::sharedSku($source->sku, strtolower(Str::random(12))),
                    'slug' => 'configured-' . Str::uuid(), 'store_id' => $source->store_id, 'name' => $source->name, 'price' => $source->price,
                ]);
                $row->save();
                $configuration = new ProductConfiguration([
                    'store_id' => $source->store_id, 'product_id' => $source->catalog_id, 'source_product_id' => $source->id,
                    'sellable_product_id' => $row->id, 'selection_hash' => $hash,
                ]);
            }
            $configuration->selections = $selections;
            $configuration->save();
            $this->writeConfiguredRow($configuration);

            return Product::query()->findOrFail($configuration->sellable_product_id);
        });
    }

    /** A product whose variants hold the stock shows their sum. */
    public function refreshStock(Product $product): void
    {
        if (!$product->has_options || $product->inventory_tracking !== 'variant') {
            return;
        }
        $rows = DB::connection('tenant')->table('products')->where('parent_id', $product->id)->where('item_type', Product::ITEM_TYPE_VARIANT)
            ->whereIn('id', ProductVariant::query()->where('product_id', $product->id)->select('sellable_product_id'));
        DB::connection('tenant')->table('products')->where('id', $product->id)->update(['current_stock' => (int) $rows->sum('current_stock')]);
    }

    /** @return array<int, array{kind: string, name: string, value: string}> */
    public function variantChoices(Product $variantRow): array
    {
        $variant = $variantRow->getAttribute('item_type') === Product::ITEM_TYPE_VARIANT ? $variantRow->variant : null;
        if (!$variant) {
            return [];
        }
        $labels = $this->valueLabels((int) $variant->product_id);

        return array_values(array_filter(array_map(
            fn ($id) => isset($labels[$id]) ? ['kind' => 'option', 'name' => $labels[$id]['name'], 'value' => $labels[$id]['value'], 'type' => $labels[$id]['type']] : null,
            $variant->option_value_ids
        )));
    }

    /** @return array<int, array{name: string, value: string, type: string}> option value id => what it is called */
    private function valueLabels(int $productId): array
    {
        $labels = [];
        foreach ($this->options($productId, ProductOption::OPTION) as $option) {
            foreach ($option->availableValues() as $value) {
                $labels[(int) $value->id] = ['name' => $option->definition()->display_name, 'value' => $value->label, 'type' => $option->definition()->type];
            }
        }

        return $labels;
    }

    private function writeVariantRow(Product $product, ProductVariant $variant, array $labels): void
    {
        $row = $variant->sellable;
        $parent = $product->getAttributes();
        $dimensions = is_array($product->dimensions) ? $product->dimensions : [];
        foreach (['weight', 'width', 'height', 'depth'] as $side) {
            if ($variant->{$side} !== null) {
                $dimensions[$side] = $variant->{$side};
            }
        }
        $choices = array_filter(array_map(fn ($id) => isset($labels[$id]) ? "{$labels[$id]['name']}: {$labels[$id]['value']}" : null, $variant->option_value_ids));

        $this->write($row, array_intersect_key($parent, array_flip(self::INHERITED)) + [
            'name'                  => $this->rowName($product->name, $choices),
            'price'                 => $variant->price ?? $parent['price'],
            // A variant with its own price is not on the product's sale.
            'sale_price'            => $variant->sale_price ?? ($variant->price === null ? $parent['sale_price'] : null),
            'msrp'                  => $variant->msrp ?? $parent['msrp'],
            'cost_price'            => $variant->cost_price ?? $parent['cost_price'],
            'dimensions'            => json_encode($dimensions),
            'weight'                => $variant->weight ?? ($parent['weight'] ?? 0),
            'track_inventory'       => $product->track_inventory ? 1 : 0,
            'purchasability_status' => $variant->is_purchasable ? $parent['purchasability_status'] : 'notAvailable',
            'allow_purchase'        => $variant->is_purchasable && ($parent['allow_purchase'] ?? 1) ? 1 : 0,
            'is_featured'           => 0,
        ]);
    }

    private function writeConfiguredRow(ProductConfiguration $configuration): void
    {
        $row = Product::query()->find($configuration->sellable_product_id);
        $source = Product::query()->find($configuration->source_product_id);
        if (!$row || !$source) {
            return;
        }
        $attributes = $source->getAttributes();
        $dimensions = is_array($source->dimensions) ? $source->dimensions : [];
        $dimensions['weight'] = ModifierPricing::weight(\App\Services\Shipping\ShippingPackageBuilder::unitWeight($source), $configuration->selections);
        $choices = array_map(fn ($selection) => "{$selection['name']}: {$selection['label']}", $configuration->selections);

        $this->write($row, array_intersect_key($attributes, array_flip(self::INHERITED)) + [
            'sku'                   => Product::sharedSku($source->sku, (string) $row->id),
            'name'                  => $this->rowName($source->name, $choices),
            'price'                 => ModifierPricing::price((float) $source->price, $configuration->selections),
            'sale_price'            => (float) $source->sale_price > 0 ? ModifierPricing::price((float) $source->sale_price, $configuration->selections) : null,
            'msrp'                  => $attributes['msrp'] ?? null,
            'cost_price'            => $attributes['cost_price'] ?? null,
            'dimensions'            => json_encode($dimensions),
            'weight'                => $dimensions['weight'],
            'track_inventory'       => $attributes['track_inventory'] ?? 0,
            'purchasability_status' => $attributes['purchasability_status'] ?? null,
            'allow_purchase'        => $attributes['allow_purchase'] ?? 1,
            'is_featured'           => 0,
        ]);
    }

    private function write(Product $row, array $columns): void
    {
        $row->setRawAttributes(array_merge($row->getAttributes(), $columns));
        $row->save();
    }

    /** "T-shirt (Size: L, Color: Red)": emails, invoices, exports and Stripe show the choice without knowing about options. */
    private function rowName(string $name, array $choices): string
    {
        return Str::limit($choices === [] ? $name : $name . ' (' . implode(', ', $choices) . ')', 250);
    }

    /** @return array<string, array> combination key => its values */
    private function combinations(Collection $options): array
    {
        $rows = $options->isEmpty() ? [] : [[]];
        foreach ($options as $option) {
            $values = $option->availableValues()->all();
            $next = [];
            foreach ($rows as $row) {
                foreach ($values as $value) {
                    $next[] = [...$row, $value];
                }
            }
            $rows = $next;
        }
        $result = [];
        foreach ($rows as $row) {
            $ids = array_map(fn ($value) => (int) $value->id, $row);
            sort($ids);
            $result[implode('-', $ids)] = $row;
        }

        return $result;
    }

    private function retire(ProductVariant $variant): void
    {
        foreach (ProductConfiguration::query()->where('source_product_id', $variant->sellable_product_id)->get() as $configuration) {
            $this->retireRow((int) $configuration->sellable_product_id);
            $configuration->delete();
        }
        DB::connection('tenant')->table('price_list_records')->where('product_id', $variant->sellable_product_id)->delete();
        $variant->delete();
        $this->retireRow((int) $variant->sellable_product_id);
    }

    /** Orders keep their row (its name and SKU are shown on them); a row nobody ordered is deleted. */
    private function retireRow(int $rowId): void
    {
        $tenant = DB::connection('tenant');
        $tenant->table('carts')->where('product_id', $rowId)->delete();
        $isOrdered = $tenant->table('order_items')->where('product_id', $rowId)->exists()
            || $tenant->table('order_cart_item_products')->where('product_id', $rowId)->exists();
        if ($isOrdered) {
            $sku = Product::sharedSku(Product::query()->find($rowId)?->sku, (string) $rowId);
            $tenant->table('products')->where('id', $rowId)->update(['sku' => $sku, 'visible_on_storefront' => 0, 'allow_purchase' => 0, 'purchasability_status' => 'notAvailable']);
        } else {
            Product::query()->find($rowId)?->delete();
        }
    }

    /** @return array<string, true> SKUs in use, lower case */
    public function skus(int $storeId, array $exceptIds = []): array
    {
        return Product::withVariants()->toBase()->where('store_id', $storeId)->whereNotNull('sku')
            ->where(fn ($match) => $match->whereNull('item_type')->orWhereNotIn('item_type', [Product::ITEM_TYPE_CONFIGURED, Product::ITEM_TYPE_VARIANT])
                // A retired variant, kept for its orders, frees its SKU.
                ->orWhereIn('id', ProductVariant::query()->where('store_id', $storeId)->select('sellable_product_id')))
            ->when($exceptIds, fn ($query) => $query->whereNotIn('id', $exceptIds))
            ->pluck('sku')->mapWithKeys(fn ($sku) => [mb_strtolower($sku) => true])->all();
    }

    private function newSku(Product $product, array $values, array &$taken): string
    {
        $parts = array_map(fn ($value) => mb_strtoupper(Str::limit(Str::slug($value->label) ?: (string) $value->id, 12, '')), $values);
        $base = Str::limit(($product->sku ?: "P{$product->id}") . '-' . implode('-', $parts), 240, '');
        $sku = $base;
        for ($number = 2; isset($taken[mb_strtolower($sku)]); $number++) {
            $sku = "{$base}-{$number}";
        }
        $taken[mb_strtolower($sku)] = true;

        return $sku;
    }
}
