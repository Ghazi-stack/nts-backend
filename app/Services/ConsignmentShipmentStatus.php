<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderConsignment;
use App\Models\OrderTimeline;
use App\Models\Shipment;

/**
 * A multi-address order's status follows its consignment shipments, as in
 * BigCommerce:
 *
 * - some units shipped         => "Partially Shipped"
 * - every consignment shipped in full => "Shipped"
 * - none shipped (after a shipment was deleted) => "Awaiting Shipment"
 *
 * Only multi-address orders are changed, and only from a fulfilment status:
 * a cancelled, refunded, completed (and so on) order keeps its status.
 * Single-address orders are never touched here.
 *
 * Saving the order runs OrderStatusNotificationObserver, so the customer is
 * emailed only when the store checked that status in Settings > Order
 * notifications.
 */
class ConsignmentShipmentStatus
{
    public const PARTIALLY_SHIPPED = 'Partially Shipped';
    public const SHIPPED = 'Shipped';
    public const AWAITING_SHIPMENT = 'Awaiting Shipment';

    /** Statuses the shipments may move an order from. */
    public const FULFILMENT_STATUSES = [
        'Pending',
        'Awaiting Fulfillment',
        'Awaiting Shipment',
        'Awaiting Pickup',
        self::PARTIALLY_SHIPPED,
        self::SHIPPED,
    ];

    /**
     * The status the order's shipments call for, or null when the order is
     * not a multi-address order or its status is left alone.
     */
    public function expectedStatus(Order $order): ?string
    {
        if (!$order->is_multi_address || !OrderConsignment::installed()) {
            return null;
        }
        if (!in_array((string) $order->status, self::FULFILMENT_STATUSES, true)) {
            return null;
        }

        $consignmentIds = OrderConsignment::where('order_id', $order->id)->pluck('id');
        if ($consignmentIds->isEmpty()) {
            return null;
        }

        $shipped = Shipment::where('order_id', $order->id)
            ->whereIn('consignment_id', $consignmentIds)
            ->distinct()
            ->count('consignment_id');

        if ($shipped === 0) {
            // Only a shipment status falls back; a never-shipped order keeps its own.
            return in_array((string) $order->status, [self::PARTIALLY_SHIPPED, self::SHIPPED], true)
                ? self::AWAITING_SHIPMENT
                : null;
        }

        // An address can ship in parts: it counts once nothing of it is left.
        // A fresh order, so a shipment just made or deleted is counted.
        $freshOrder = Order::withTrashed()->find($order->id) ?? $order;
        $unitsLeft = app(OrderFulfillment::class)->progress($freshOrder)['totalRemaining'];

        return $shipped >= $consignmentIds->count() && $unitsLeft === 0 ? self::SHIPPED : self::PARTIALLY_SHIPPED;
    }

    /**
     * Applies expectedStatus(). Returns the new status when it changed.
     */
    public function sync(Order $order): ?string
    {
        $newStatus = $this->expectedStatus($order);
        $previousStatus = (string) $order->status;
        if ($newStatus === null || $newStatus === $previousStatus) {
            return null;
        }

        $order->status = $newStatus;
        $order->save();

        OrderTimeline::addEvent($order->id, $order->store_id, 'status_changed', 'Order status changed', [
            'previous_status' => $previousStatus,
            'new_status'      => $newStatus,
            'reason'          => 'consignment_shipments',
        ], 'dot');

        StoreLogService::staffOrderAction(
            $order,
            'Order #' . StoreLogService::orderNumber($order) . ' status changed from "' . $previousStatus . '" to "' . $newStatus . '" (shipments)',
            'order_status_change',
            ['status' => $previousStatus],
            ['status' => $newStatus]
        );

        return $newStatus;
    }
}
