<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MyOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            // Public order id: order number, or the internal id for drafts.
            'id' => $this->public_id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'total_amount' => $this->total_amount,
            'currencyCode'       => $this->currency_code,
            'currencySymbol'     => $this->currency_symbol,
            'exchangeRate'       => $this->exchange_rate,
            'created_at' => $this->created_at?->toDateTimeString(),
            'updated_at' => $this->updated_at?->toDateTimeString(),
            'createdAtFormatted' => \App\Support\StoreFormat::dateTime($this->created_at, $this->store_id),
            'updatedAtFormatted' => \App\Support\StoreFormat::dateTime($this->updated_at, $this->store_id),

            // ✅ RETURN REQUEST OBJECT
            'returnRequest' => $this->returnRequest ? [
                'id'           => $this->returnRequest->id,
                'reason'       => $this->returnRequest->reason,
                'returnAction' => $this->returnRequest->returnAction,
                'comments'     => $this->returnRequest->comments,
                'status'       => $this->returnRequest->status,
                'isSubmit'     => (bool) $this->returnRequest->is_submit,
                'createdAt'    => $this->returnRequest->created_at?->toDateTimeString(),
                'createdAtFormatted' => \App\Support\StoreFormat::dateTime($this->returnRequest->created_at, $this->store_id),
            ] : null,

            'products' => $this->items->map(function ($item) {
                return [
                    'id'       => $item->product->id,
                    'name'     => $item->product->name,
                    'quantity' => $item->quantity,
                    'price'    => $item->price,
                    'image'    => ProductImageResource::collection($item->product->images),
                ];
            }),
        ];
    }
}
