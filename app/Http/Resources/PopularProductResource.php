<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PopularProductResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'sku'        => $this->sku,
            'price'      => $this->price,
            'msrp'       => $this->msrp,
            'brand'      => new BrandResource($this->whenLoaded('brand')),

            // Only primary image
            'image' => ProductImageResource::collection($this->whenLoaded('images')),
            'purchasabilityStatus' => $this->purchasability_status,
            'allowPurchase' => $this->allow_purchase,
            'minPurchaseQuantity' => $this->min_purchase_quantity,
            'maxPurchaseQuantity' => $this->max_purchase_quantity,
            'trackInventory' => $this->track_inventory,
            'currentStock' => $this->current_stock,
            // What can be sold, as on the product page (ProductResource).
            ...app(\App\Services\StockPolicy::class)->productFields($this->resource),
            'availabilityText' => optional($this->content)->availability_text,
            'pageTitle' => $this->seo->page_title ?? null,
            'productUrl' => $this->seo->product_url ?? null,
            'metaDescription' => $this->seo->meta_description ?? null,
        ];
    }
}
