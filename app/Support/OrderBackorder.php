<?php

namespace App\Support;

use App\Models\Order;
use App\Models\OrderItem;

/**
 * What of an order line was ready to ship and what was backordered when the
 * order was placed or last edited. Later stock changes do not change it.
 */
final class OrderBackorder
{
    /**
     * @param array<int, int> $refundedUnits order item id => units refunded
     * @return array{quantityReadyToShip: int, quantityBackordered: int, quantityBackorderedRefunded: int, backorderMessage: ?string}
     */
    public static function line(OrderItem $item, array $refundedUnits = []): array
    {
        $backordered = (int) $item->quantity_backordered;

        return [
            'quantityReadyToShip'         => max(0, (int) $item->quantity - $backordered),
            'quantityBackordered'         => $backordered,
            // BigCommerce's "Backordered: 4 (2 refunded)".
            'quantityBackorderedRefunded' => min($backordered, $refundedUnits[(int) $item->id] ?? 0),
            'backorderMessage'            => $backordered > 0 ? $item->backorder_message : null,
        ];
    }

    /**
     * Units refunded per line. Uses the refunds the endpoint loaded; else one
     * query, and only for an order with units on backorder.
     *
     * @return array<int, int> order item id => units
     */
    public static function refundedUnits(Order $order): array
    {
        if (!$order->items->contains(fn ($item) => (int) $item->quantity_backordered > 0)) {
            return [];
        }
        if ($order->relationLoaded('refunds') && $order->refunds->every(fn ($refund) => $refund->relationLoaded('items'))) {
            return $order->refunds->flatMap->items->whereNotNull('order_item_id')->groupBy('order_item_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'))->all();
        }
        try {
            return \App\Models\OrderRefundItem::query()
                ->where('order_id', $order->id)
                ->whereNotNull('order_item_id')
                ->groupBy('order_item_id')
                ->selectRaw('order_item_id, SUM(quantity) AS units')
                ->pluck('units', 'order_item_id')
                ->map(fn ($units) => (int) $units)
                ->all();
        } catch (\Illuminate\Database\QueryException) {
            return []; // no refunds in this database
        }
    }
}
