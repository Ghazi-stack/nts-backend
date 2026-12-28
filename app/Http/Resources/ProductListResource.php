<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ProductListResource extends JsonResource
{
    public function toArray($request)
    {

        $dimensions = [];
        if (is_array($this->dimensions)) {
            $dimensions = $this->dimensions;
        } elseif ($this->dimensions) {
            $decoded = json_decode($this->dimensions, true);
            if (is_array($decoded)) {
                $dimensions = $decoded;
            }
        }

        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'sku'        => $this->sku,
            'price'      => $this->price,
            'quantity'   => $this->quantity,
            'msrp'       => $this->msrp,
            'brand'      => new BrandResource($this->whenLoaded('brand')),

            // Only minimal data from categories
            'categoryIds' => $this->whenLoaded(
                'categories',
                fn() =>
                $this->categories->map(fn($cat) => [
                    'id'   => $cat->id,
                    'name' => $cat->name
                ])
            ),

            'dimensions' => [
                'weight' => $dimensions['weight'] ?? 0,
                'width'  => $dimensions['width'] ?? 0,
                'height' => $dimensions['height'] ?? 0,
                'depth'  => $dimensions['depth'] ?? 0,
            ],
            // The store's units (values are stored in them, never converted)
            // and the values formatted with its decimals and separators.
            ...app(\App\Services\StoreLocalization::class)->measurementPayload(
                $dimensions,
                \App\Support\StoreFormat::store($this->store_id)
            ),
            // Only primary image
            'image' => ProductImageResource::collection($this->whenLoaded('images')),

            // Stock & visibility    

            'salePrice' => $this->sale_price,
            // Merchant-only: left out of storefront responses.
            'costPrice' => $this->when(!$request->is('api/web/*'), $this->cost_price),
            'freeShipping' => $this->free_shipping,
            'fixedShippingCost' => $this->fixed_shipping_cost,
            'trackInventory' => $this->track_inventory,
            'lowStock' => $this->low_stock,
            'minPurchaseQuantity' => $this->min_purchase_quantity,
            'maxPurchaseQuantity' => $this->max_purchase_quantity,
            // Storefront: a pre-order released with "remove on this date" is available.
            'purchasabilityStatus' => $request->is('api/web/*') ? \App\Services\Catalog\PreOrders::status($this->resource) : $this->purchasability_status,
            ...\App\Services\Catalog\PreOrders::fields($this->resource),
            'hasOptions' => (bool) $this->has_options,
            'priceRange' => app(\App\Services\Catalog\OptionPresenter::class)->priceRange($this->resource),
            'currentStock' => $this->current_stock,
            // What can be sold: on hand and on backorder.
            ...app(\App\Services\StockPolicy::class)->productFields($this->resource),
            // Merchant-only: left out of storefront responses.
            ...($request->is('api/web/*') ? [] : \Illuminate\Support\Arr::only(
                app(\App\Services\StockPolicy::class)->merchantFields($this->resource),
                ['backorderLimit', 'qtyBackordered']
            )),
            'Price' => $this->price,
            'allowPurchase' => $this->allow_purchase,
            'hasDuplicate' => $this->is_duplicate,
            'isRedirect' => $this->is_redirect,
            'parentId' => $this->parent_id,

            'callPricing' => $this->call_pricing,
            'callForPricingLabel' => $this->call_Pricing_Label,
            'callForPricingPhone' => $this->call_Pricing_Phone,
            // What the shopper pays: sale price and bulk pricing tiers.
            ...\App\Services\ProductPricing::fields($this->resource),
            'isFeatured'   => $this->is_featured,
            'isVisible'    => $this->visible_on_storefront,
            'pageTitle' => optional($this->seo)->page_title,
            'productUrl' => optional($this->seo)->product_url,
            'metaDescription' => optional($this->seo)->meta_description,
        ];
    }
}
