<?php

namespace App\Services;

use App\Models\InventorySetting;
use App\Models\Order;
use App\Models\OrderTimeline;
use Illuminate\Support\Facades\Log;

/**
 * Settings > Inventory "Automatically adjust stock levels when the order
 * status is updated to Refunded or Cancelled" (off by default), for cancelled
 * orders. Refunds return their own stock (OrderRefundService).
 */
class OrderStockReturn
{
    /** Call once, when the order's status has just changed to Cancelled. */
    public function onCancelled(Order $order): void
    {
        try {
            $enabled = (bool) InventorySetting::query()->where('store_id', $order->store_id)
                ->value('auto_adjust_stock_on_refund_cancel');
            // Once per order: cancelled, reopened and cancelled again must
            // not return the same units twice.
            if (!$enabled || OrderTimeline::query()->where('order_id', $order->id)->where('event_type', 'stock_returned')->exists()) {
                return;
            }

            $units = 0;
            foreach ($order->items()->get() as $item) {
                // Backordered units come off Qty backordered, the rest goes back on hand.
                if (app(InventoryStock::class)->giveBack((int) $order->store_id, (int) $item->product_id, (int) $item->quantity, (int) $item->quantity_backordered)) {
                    $units += (int) $item->quantity;
                }
            }
            if ($units > 0) {
                OrderTimeline::addEvent($order->id, $order->store_id, 'stock_returned', 'Stock returned for cancelled order', ['units' => $units], 'dot');
            }
        } catch (\Throwable $e) {
            Log::error('Stock return on cancel failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}
