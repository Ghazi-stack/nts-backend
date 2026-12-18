<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id'               => $this->id,
            // Public order id (order number); shipments.order_id stays internal.
            'orderId'          => $this->order?->public_id,
            'shippedTo'        => $this->shipped_to,
            'dateShipped'      => $this->date_shipped,
            'shippingMethod'   => $this->shipping_method,
            // The column is spelled shipments.tracking_carrie (tenant schema).
            'trackingCarrier'  => $this->tracking_carrie ?? null,
            'shippedBy'        => $this->shipped_by,
            'packingSlipNotes' => $this->packing_slip_note,
            'trackingNumber'   => $this->tracking_number,
            // Store-local dates in the store's date format.
            'createdAt'        => \App\Support\StoreFormat::date($this->created_at, $this->store_id),
            'orderDate'        => \App\Support\StoreFormat::date(optional($this->order)->created_at, $this->store_id),
            'dateShippedFormatted' => \App\Support\StoreFormat::calendarDate($this->date_shipped, $this->store_id),
            // ISO-8601 dates (additive): calendar date for the ship date,
            // timestamps with offset for the rest.
            'dateShippedIso'   => \App\Support\StorefrontOrderAccess::isoDate($this->date_shipped),
            'createdAtIso'     => \App\Support\StorefrontOrderAccess::iso($this->created_at),
            'orderDateIso'     => \App\Support\StorefrontOrderAccess::iso(optional($this->order)->created_at),

            // Multi-address orders: the consignment this shipment covers (null otherwise).
            'consignmentId'    => $this->consignment_id ?? null,

            // A consignment shipment lists only that consignment's items.
            'orderProducts'    => $this->order?->items->when(
                !empty($this->consignment_id),
                fn ($items) => $items->where('consignment_id', $this->consignment_id)->values()
            )->map(function ($item) {
                $product = $item->product;

                return [
                    // A custom product has its own name (no catalog product).
                    'productName' => $product->name ?? ($item->displayName() ?: ''),
                    'quantity'    => $item->quantity,
                    'price'       => $item->price,
                    'total'       => $item->quantity * $item->price,
                    'productUrl'  => $product?->seo?->product_url ?? null,
                ];
            }) ?? [],

            'order' => $this->when(
                $this->relationLoaded('order') && $this->order,
                fn() => new OrderResource($this->order)
            ),
        ];
    }
}
