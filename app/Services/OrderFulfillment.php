<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use Illuminate\Support\Collection;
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
     * $consignmentId: only that shipping address of a multi-address order.
     * A shipment with a consignment holds units of that address; one without
     * counts for the whole order. Custom products (no catalog product) are
     * counted together under product id 0.
     *
     * @return array{ordered: array<int,int>, shipped: array<int,int>, remaining: array<int,int>,
     *   totalOrdered: int, totalShipped: int, totalRemaining: int, hasShipment: bool,
     *   lineShipped: array<int,int>}  lineShipped: order item id => units shipped
     */
    public function progress(Order $order, ?int $consignmentId = null): array
    {
        $order->loadMissing('items');
        $order->loadMissing(self::itemsReady() ? 'shipments.items' : 'shipments');

        // Units shipped per address (0: not tied to one address).
        $shippedUnits = [];
        $wholeAddresses = [];
        $hasShipment = false;
        foreach ($order->shipments as $shipment) {
            $address = (int) $shipment->consignment_id;
            $hasShipment = $hasShipment || $consignmentId === null || $address === 0 || $address === $consignmentId;
            $rows = self::itemsReady() ? $shipment->items : collect();
            if ($rows->isEmpty()) {
                $wholeAddresses[$address] = true; // everything of the address (or of the order)
                continue;
            }
            foreach ($rows as $row) {
                $shippedUnits[$address][(int) $row->product_id] = ($shippedUnits[$address][(int) $row->product_id] ?? 0) + (int) $row->quantity;
            }
        }

        $ordered = [];
        $done = [];
        $lineShipped = [];
        foreach ($order->items as $item) {
            $address = (int) $item->consignment_id;
            $productId = (int) $item->product_id;
            $quantity = (int) $item->quantity;
            if (isset($wholeAddresses[0]) || isset($wholeAddresses[$address])) {
                $units = $quantity;
            } else {
                $units = 0;
                foreach (array_unique([$address, 0]) as $source) {
                    $taken = min($quantity - $units, $shippedUnits[$source][$productId] ?? 0);
                    if ($taken > 0) {
                        $shippedUnits[$source][$productId] -= $taken;
                        $units += $taken;
                    }
                }
            }
            if ($consignmentId !== null && $address !== $consignmentId) {
                continue;
            }
            $ordered[$productId] = ($ordered[$productId] ?? 0) + $quantity;
            $done[$productId] = ($done[$productId] ?? 0) + $units;
            $lineShipped[(int) $item->id] = $units;
        }

        $remaining = [];
        foreach ($ordered as $productId => $quantity) {
            $remaining[$productId] = $quantity - $done[$productId];
        }

        return [
            'ordered'        => $ordered,
            'shipped'        => $done,
            'remaining'      => $remaining,
            'totalOrdered'   => array_sum($ordered),
            'totalShipped'   => array_sum($done),
            'totalRemaining' => array_sum($remaining),
            'hasShipment'    => $hasShipment,
            'lineShipped'    => $lineShipped,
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
     * @param  array<int, array<string, mixed>>|null  $lines  productId + quantity (productId 0: custom products)
     * @param  ?int  $consignmentId  the shipping address of a multi-address order
     * @return array<int, int>  product id => quantity (> 0)
     * @throws ValidationException
     */
    public function quantitiesToShip(Order $order, ?array $lines, ?int $consignmentId = null): array
    {
        $remaining = $this->progress($order, $consignmentId)['remaining'];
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
        // Several custom products share product id 0, so a part of them could
        // not be told apart on the packing slip: they ship together.
        $customLines = $order->items->filter(fn ($item) => (int) $item->product_id === 0
            && ($consignmentId === null || (int) $item->consignment_id === $consignmentId));
        if (isset($quantities[0]) && $quantities[0] < $remaining[0] && $customLines->count() > 1) {
            throw ValidationException::withMessages(['products' => 'Ship the custom products of this order together (' . $remaining[0] . ' left).']);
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
     * The order lines a shipment holds and the units of each: its saved
     * quantities, or every unit when it has none (the whole order, or the
     * whole address of a consignment shipment).
     *
     * @param  iterable<OrderItem>  $orderItems
     * @return Collection<int, array{item: OrderItem, quantity: int}>
     */
    public static function shipmentLines(Shipment $shipment, iterable $orderItems): Collection
    {
        $address = (int) $shipment->consignment_id;
        $orderItems = collect($orderItems)
            ->filter(fn ($item) => $address === 0 || (int) $item->consignment_id === $address)
            ->values();
        $rows = self::itemsReady() ? $shipment->items : collect();
        if ($rows->isEmpty()) {
            return $orderItems->map(fn ($item) => ['item' => $item, 'quantity' => (int) $item->quantity])
                ->filter(fn ($line) => $line['quantity'] > 0)->values();
        }

        $units = $rows->groupBy('product_id')->map(fn ($group) => (int) $group->sum('quantity'))->all();
        $linesLeft = $orderItems->countBy(fn ($item) => (int) $item->product_id)->all();

        return $orderItems->map(function ($item) use (&$units, &$linesLeft) {
            $productId = (int) $item->product_id;
            $left = $units[$productId] ?? 0;
            // The product's last line takes what is left, also when the
            // order was edited to fewer units after it shipped.
            $quantity = --$linesLeft[$productId] === 0 ? $left : min($left, (int) $item->quantity);
            $units[$productId] = $left - $quantity;

            return ['item' => $item, 'quantity' => $quantity];
        })->filter(fn ($line) => $line['quantity'] > 0)->values();
    }

    /** "2 x Widget, 1 x Gadget" of a shipment, for the order timeline. */
    public static function describe(Shipment $shipment, Order $order): string
    {
        $items = $order->items()->with('product:id,name')->get();

        return self::shipmentLines($shipment, $items)
            ->groupBy(fn ($line) => $line['item']->product_id ?: 'custom-' . $line['item']->id)
            ->map(fn ($lines) => $lines->sum('quantity') . ' x '
                . ($lines[0]['item']->displayName() ?: 'Product #' . $lines[0]['item']->product_id))
            ->implode(', ');
    }
}
