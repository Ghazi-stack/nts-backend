<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ReturnRequestResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id'           => $this->id,
            // Public order id (order number); return_requests.order_id stays internal.
            'orderId'      => $this->order?->public_id,
            'orderNumber'  => optional($this->order)->order_number,
            'customerId'   => optional($this->order?->customer)->id,
            'customerName' => optional($this->order?->customer)->name
                ?? trim(implode(' ', array_filter([
                    optional($this->order?->customer)->first_name,
                    optional($this->order?->customer)->last_name,
                ])))
                ?: optional($this->user)->name,
            'reason'       => $this->reason,
            'returnAction' => $this->returnAction,
            'comments'     => $this->comments,
            'status'       => $this->status,
            'is_submit'    => (bool) $this->is_submit,
            'createdAt'    => $this->created_at?->format('Y-m-d H:i:s'),
            'createdAtFormatted' => \App\Support\StoreFormat::dateTime($this->created_at, $this->store_id ?? null),

            'product' => $this->order
                ? $this->order->items
                ->filter(fn($item) => $item->product !== null)
                ->map(fn($item) => new ProductResource($item->product))
                ->values()
                : [],
        ];
    }
}
