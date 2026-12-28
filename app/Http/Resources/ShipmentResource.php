<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
{
    public function toArray($request)
    {
        // The products in this shipment: "quantity" is what it ships.
        $products = \App\Services\OrderFulfillment::shipmentLines($this->resource, $this->order?->items ?? [])->map(function ($line) {
            ['item' => $item, 'quantity' => $quantity] = $line;

            return [
                'productId'       => $item->product_id,
                // A custom product has its own name (no catalog product).
                'productName'     => $item->displayName(),
                'quantity'        => $quantity,
                'orderedQuantity' => $item->quantity,
                'price'           => $item->price,
                'total'           => $quantity * $item->price,
                'productUrl'      => $item->product?->seo?->product_url ?? null,
            ];
        });

        return [
            'id'               => $this->id,
            // Public order id (order number); shipments.order_id stays internal.
            'orderId'          => $this->order?->public_id,
            'shippedTo'        => $this->shipped_to,
            'dateShipped'      => $this->date_shipped,
            'shippingMethod'   => $this->shipping_method,
            // New: readable name (By Weight, not flat_rate_weight).
            'shippingMethodName' => \App\Support\ShippingMethodLabel::for($this->shipping_method, $this->order),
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

            // Units in this shipment (all products). A consignment shipment
            // lists only that consignment's items.
            'totalItems'       => (int) $products->sum('quantity'),
            'orderProducts'    => $products,

            'order' => $this->when(
                $this->relationLoaded('order') && $this->order,
                fn() => new OrderResource($this->order)
            ),
        ];
    }
}
