<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductVariant;
use App\Services\ProductPricing;
use App\Services\StockPolicy;
use App\Support\CatalogFeatures;
use Illuminate\Support\Facades\Storage;

/** Options, modifiers and variants as API data (camelCase). */
class OptionPresenter
{
    public function __construct(private VariantCatalog $variants, private StockPolicy $stock)
    {
    }

    /** The product page: what can be chosen, and what each variant costs. */
    public function storefront(Product $product): array
    {
        if (!CatalogFeatures::ready() || !$product->has_options) {
            return ['options' => [], 'modifiers' => [], 'variants' => []];
        }
        $variants = $this->variantRows($product)->map(function (ProductVariant $variant) {
            $row = $variant->sellable;

            return [
                'id'                 => (int) $variant->id,
                // For the cart, orders and shipping, like any product id.
                'productId'          => (int) $row->id,
                'optionValueIds'     => $variant->option_value_ids,
                'sku'                => $row->sku,
                'price'              => (float) $row->price,
                'salePrice'          => $row->sale_price === null ? null : (float) $row->sale_price,
                'msrp'               => $row->msrp === null ? null : (float) $row->msrp,
                ...ProductPricing::fields($row),
                'dimensions'         => $row->dimensions ?? [],
                'mpn'                => $row->identifiers?->mpn,
                'upc'                => $row->identifiers?->upc,
                'gtin'               => $row->identifiers?->gtin,
                'imageUrl'           => $this->imageUrl($variant),
                'isPurchasable'      => (bool) $row->allow_purchase,
                'trackInventory'     => (bool) $row->track_inventory,
                'currentStock'       => (int) SellableItems::stockSource($row)->current_stock,
                ...$this->stock->productFields($row),
                'isInStock'          => $this->stock->canSell($row, 1),
            ];
        })->values();

        // Settings > Inventory "when an option is out of stock".
        $action = $this->stock->settings((int) $product->store_id)?->option_no_longer_sold;
        $sellable = $variants->filter(fn ($variant) => $variant['isPurchasable'] && $variant['isInStock'])->flatMap(fn ($variant) => $variant['optionValueIds'])->unique()->flip();
        $all = $this->variants->options((int) $product->id);
        $options = $all->where('kind', ProductOption::OPTION)->map(function ($option) use ($sellable, $action) {
            $data = $this->option($option);
            $data['values'] = array_map(function ($value) use ($sellable, $action) {
                $isAvailable = $sellable->has($value['id']);

                return $value + ['isAvailable' => $isAvailable, 'isHidden' => !$isAvailable && self::hidesOptions($action), 'isMarkedOutOfStock' => !$isAvailable && self::marksOptions($action)];
            }, $data['values']);

            return $data;
        });

        return [
            'options'   => $options->values()->all(),
            'modifiers' => $all->where('kind', ProductOption::MODIFIER)->map(fn ($option) => $this->option($option, true))->values()->all(),
            'variants'  => $variants->all(),
        ];
    }

    public function dashboard(Product $product): array
    {
        $all = $this->variants->options((int) $product->id);

        return [
            'productId'         => (int) $product->id,
            'hasOptions'        => (bool) $product->has_options,
            // none | product | variant
            'inventoryTracking' => $product->inventory_tracking === 'variant' ? 'variant' : ($product->track_inventory ? 'product' : 'none'),
            'options'           => $all->where('kind', ProductOption::OPTION)->map(fn ($option) => $this->option($option))->values(),
            'modifiers'         => $all->where('kind', ProductOption::MODIFIER)->map(fn ($option) => $this->option($option))->values(),
            'variants'          => $this->variantRows($product)->map(fn ($variant) => $this->variant($variant))->values(),
        ];
    }

    public function variant(ProductVariant $variant): array
    {
        $row = $variant->sellable;

        return [
            'id'             => (int) $variant->id,
            'productId'      => (int) $row->id,
            'optionValueIds' => $variant->option_value_ids,
            'choices'        => $this->variants->variantChoices($row),
            'sku'            => $row->sku,
            // null: the product's own value is used.
            'price'          => $variant->price,
            'salePrice'      => $variant->sale_price,
            'msrp'           => $variant->msrp,
            'costPrice'      => $variant->cost_price,
            'weight'         => $variant->weight,
            'width'          => $variant->width,
            'height'         => $variant->height,
            'depth'          => $variant->depth,
            'calculatedPrice' => ProductPricing::basePrice($row),
            'mpn'            => $row->identifiers?->mpn,
            'upc'            => $row->identifiers?->upc,
            'gtin'           => $row->identifiers?->gtin,
            'bpn'            => $row->identifiers?->bpn,
            'isPurchasable'  => (bool) $variant->is_purchasable,
            'imageId'        => $variant->image_id,
            'imageUrl'       => $this->imageUrl($variant),
            'currentStock'   => (int) $row->current_stock,
            'lowStock'       => (int) $row->low_stock,
            ...$this->stock->merchantFields($row),
        ];
    }

    public function option(ProductOption $option, bool $withPickedProducts = false): array
    {
        $definition = $option->definition();
        $picked = $withPickedProducts && $definition->type === ProductOption::PICK_LIST
            ? Product::query()->with('images')->whereIn('id', $definition->values->map(fn ($value) => $value->settings['productId'] ?? 0))->get()->keyBy('id')
            : collect();

        return [
            'id'             => (int) $option->id,
            'sharedOptionId' => $option->shared_option_id,
            'kind'           => $option->kind,
            'name'           => $definition->name,
            'displayName'    => $definition->display_name,
            'type'           => $definition->type,
            'isRequired'     => (bool) $option->is_required,
            'settings'       => (object) ($definition->settings ?? []),
            'values'         => $definition->values->map(function ($value) use ($picked) {
                $product = $picked->get($value->settings['productId'] ?? 0);

                return ['id' => (int) $value->id, 'label' => $value->label, 'isDefault' => (bool) $value->is_default]
                    + ($value->settings ?? [])
                    + ($product ? ['product' => [
                        'id' => (int) $product->id, 'name' => $product->name, 'sku' => $product->sku,
                        'calculatedPrice' => ProductPricing::basePrice($product),
                        'imageUrl' => $product->images->sortByDesc('is_primary')->first()?->path ? Storage::disk('s3')->url($product->images->sortByDesc('is_primary')->first()->path) : null,
                        'isInStock' => $this->stock->canSell($product, 1),
                    ]] : []);
            })->all(),
        ];
    }

    /** Cheapest and dearest variant, for "From $x" on cards; null without variants. */
    public function priceRange(Product $product): ?array
    {
        if (!$product->has_options || !CatalogFeatures::ready()) {
            return null;
        }
        $prices = $this->variantRows($product)->filter(fn ($variant) => $variant->is_purchasable)->map(fn ($variant) => ProductPricing::basePrice($variant->sellable));

        return $prices->isEmpty() ? null : ['min' => $prices->min(), 'max' => $prices->max()];
    }

    public function imageUrl(?ProductVariant $variant): ?string
    {
        $image = $variant?->image;

        return $image ? ($image->path ? Storage::disk('s3')->url($image->path) : $image->url) : null;
    }

    private function variantRows(Product $product)
    {
        return ProductVariant::query()->with(['sellable.identifiers', 'image'])->where('product_id', $product->id)->orderBy('id')->get()->filter(fn ($variant) => $variant->sellable);
    }

    private static function hidesOptions(?string $action): bool
    {
        return str_contains(strtolower((string) $action), 'hide');
    }

    private static function marksOptions(?string $action): bool
    {
        return (bool) preg_match('/label|mark|out/i', (string) $action);
    }
}
