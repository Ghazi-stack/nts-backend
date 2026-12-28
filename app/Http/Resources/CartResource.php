<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use App\Http\Resources\ProductResource;
use Illuminate\Http\Resources\Json\JsonResource;

class CartResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'productId' => $this->product_id,
            'quantity'  => $this->quantity,
            // A variant's line: the product page it belongs to and what was chosen.
            'catalogProductId' => $this->whenLoaded('product', fn () => $this->product?->catalog_id),
            'productOptions' => $this->whenLoaded('product', fn () => $this->product
                ? \App\Support\OrderItemChoices::choices(\App\Services\Catalog\SellableItems::choices($this->product))
                : []),
            'isdraftcart' => $this->isdraftcart,
            'product'   => new ProductResource($this->whenLoaded('product')),
            // What one unit and the line cost now, sale price and bulk pricing
            // included (store default currency). order-calculate stays the
            // source for the amounts charged.
            'unitPrice' => $this->whenLoaded('product', fn () => $this->product
                ? \App\Services\ProductPricing::unitPrice($this->product, (int) ($this->pricing_quantity ?? $this->quantity))
                : null),
            'lineTotal' => $this->whenLoaded('product', fn () => $this->product
                ? round(\App\Services\ProductPricing::unitPrice($this->product, (int) ($this->pricing_quantity ?? $this->quantity)) * (int) $this->quantity, 6)
                : null),
            // Units ready to ship, on backorder and beyond what can be sold.
            'stockPosition' => $this->whenLoaded('product', fn () => $this->product
                ? app(\App\Services\StockPolicy::class)->position($this->product, (int) $this->quantity)
                : null),
        ];
    }
}
