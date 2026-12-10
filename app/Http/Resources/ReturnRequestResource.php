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

            // Currency the order was charged in (transactional currency).
            // order_items.price is stored in this currency.
            'currencyCode'   => $this->order?->currency_code,
            'currencySymbol' => $this->order?->currency_symbol,
            'exchangeRate'   => $this->order?->exchange_rate,

            // `price` stays the catalog price (default currency). The order
            // line values (transactional currency) are added next to it.
            'product' => $this->order
                ? $this->order->items
                ->filter(fn($item) => $item->product !== null)
                ->map(fn($item) => $this->withOrderLine((new ProductResource($item->product))->resolve($request), $item))
                ->values()
                : [],
        ];
    }

    private function withOrderLine(array $product, $item): array
    {
        $orderPrice = $item->price !== null ? (float) $item->price : null;
        $quantity = (int) $item->quantity;

        $product['orderItemId']    = $item->id;
        $product['orderPrice']     = $orderPrice;
        $product['orderQuantity']  = $quantity;
        $product['orderLineTotal'] = $orderPrice !== null ? round($orderPrice * $quantity, 6) : null;
        $product['currencyCode']   = $this->order?->currency_code;
        $product['currencySymbol'] = $this->order?->currency_symbol;

        return $product;
    }
}
