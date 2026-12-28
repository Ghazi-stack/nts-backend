<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * What has been shipped of an order and what is left, as in BigCommerce:
 * "Ship items" stays available until every unit is shipped, and the order is
 * "Partially Shipped" until then.
 *
 * Quantities are per product, not per order line: editing an order recreates
 * its order_items, so line ids are not stable.
 */
class OrderFulfillment
{
    public const STATUS_SHIPPED = 'Shipped';
    public const STATUS_PARTIALLY_SHIPPED = 'Partially Shipped';

    /** Orders in these statuses are not offered "Ship items". */
    private const NOT_SHIPPABLE = ['Cancelled', 'Declined', 'Refunded', 'Incomplete'];

    /** Tenant databases whose shipment_items table was seen (per process). */
    private static array $ready = [];

    /** Whether this tenant database has the shipment_items table. */
    public static function itemsReady(): bool
    {
        $database = (string) config('database.connections.tenant.database');
        if ($database !== ':memory:' && !empty(self::$ready[$database])) {
            return true;
        }
        try {
            $exists = Schema::connection('tenant')->hasTable('shipment_items');
        } catch (\Throwable) {
            return false;
        }
        if ($exists) {
            self::$ready[$database] = true;
        }

        return $exists;
    }

    /**
     * @return array{ordered: array<int,int>, shipped: array<int,int>, remaining: array<int,int>,
     *   totalOrdered: int, totalShipped: int, totalRemaining: int, hasShipment: bool}
     */
    public function progress(Order $order): array
    {
        $order->loadMissing('items');
        $ordered = [];
        foreach ($order->items as $item) {
            $ordered[(int) $item->product_id] = ($ordered[(int) $item->product_id] ?? 0) + (int) $item->quantity;
        }

        $order->loadMissing(self::itemsReady() ? 'shipments.items' : 'shipments');
        $shipped = [];
        $wholeOrder = false;
        foreach ($order->shipments as $shipment) {
            $items = self::itemsReady() ? $shipment->items : collect();
            if ($items->isEmpty()) {
                $wholeOrder = true; // made before partial shipments existed
                continue;
            }
            foreach ($items as $item) {
                $shipped[$item->product_id] = ($shipped[$item->product_id] ?? 0) + $item->quantity;
            }
        }

        $done = [];
        $remaining = [];
        foreach ($ordered as $productId => $quantity) {
            $done[$productId] = $wholeOrder ? $quantity : min($quantity, $shipped[$productId] ?? 0);
            $remaining[$productId] = $quantity - $done[$productId];
        }

        return [
            'ordered'        => $ordered,
            'shipped'        => $done,
            'remaining'      => $remaining,
            'totalOrdered'   => array_sum($ordered),
            'totalShipped'   => array_sum($done),
            'totalRemaining' => array_sum($remaining),
            'hasShipment'    => $order->shipments->isNotEmpty(),
        ];
    }

    public function canShip(Order $order, ?array $progress = null): bool
    {
        if ($order->is_draft || $order->trashed() || in_array($order->status, self::NOT_SHIPPABLE, true)) {
            return false;
        }

        return ($progress ?? $this->progress($order))['totalRemaining'] > 0;
    }

    /**
     * The product quantities of a new shipment: those sent, or everything
     * left when none are sent (the earlier whole-order request).
     *
     * @param  array<int, array<string, mixed>>|null  $lines  productId + quantity
     * @return array<int, int>  product id => quantity (> 0)
     * @throws ValidationException
     */
    public function quantitiesToShip(Order $order, ?array $lines): array
    {
        $remaining = $this->progress($order)['remaining'];
        if ($lines === null) {
            return array_filter($remaining);
        }

        $quantities = [];
        foreach ($lines as $index => $line) {
            $productId = (int) ($line['productId'] ?? 0);
            $quantity = (int) ($line['quantity'] ?? 0);
            if ($quantity === 0) {
                continue;
            }
            if (!array_key_exists($productId, $remaining)) {
                throw ValidationException::withMessages(["products.$index.productId" => 'This product is not on the order.']);
            }
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
            if ($quantities[$productId] > $remaining[$productId]) {
                throw ValidationException::withMessages([
                    "products.$index.quantity" => $remaining[$productId] === 0
                        ? 'This product has already been shipped.'
                        : 'Only ' . $remaining[$productId] . ' left to ship.',
                ]);
            }
        }
        if ($quantities === []) {
            throw ValidationException::withMessages(['products' => 'Enter a quantity to ship for at least one product.']);
        }

        return $quantities;
    }

    /** @param array<int, int> $quantities product id => quantity */
    public function saveItems(Shipment $shipment, array $quantities): void
    {
        if (!self::itemsReady()) {
            return;
        }
        foreach ($quantities as $productId => $quantity) {
            ShipmentItem::create([
                'shipment_id' => $shipment->id,
                'store_id'    => $shipment->store_id,
                'order_id'    => $shipment->order_id,
                'product_id'  => $productId,
                'quantity'    => $quantity,
            ]);
        }
    }

    /**
     * Units of a product in a shipment: its own quantity, or the ordered
     * quantity when the shipment has no items (whole order).
     */
    public static function shippedQuantity(Shipment $shipment, int $productId, int $orderedQuantity): int
    {
        $items = self::itemsReady() ? $shipment->items : collect();

        return $items->isEmpty() ? $orderedQuantity : (int) $items->where('product_id', $productId)->sum('quantity');
    }
}
