<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderTimeline;
use App\Models\OrderConsignment;
use App\Models\Shipment;
use App\Support\ShippingMethodLabel;
use App\Support\TrackingCarriers;
use Illuminate\Support\Facades\DB;

/**
 * One row of the tracking-number import wizard, as BigCommerce's
 * Orders > Tracking numbers import:
 *
 * - The order (a placed order of the store, by order number; a leading
 *   "#" is ignored) gets a new shipment of every unit not shipped yet,
 *   with the tracking number and carrier, whatever status is chosen.
 * - An order with nothing left to ship is a duplicate, unless "Override
 *   existing details": then every shipment of the order gets the new
 *   tracking number (the carrier cannot change).
 * - "Update order status to" sets the status (null: not changed). A new
 *   status emails the customer as any status change does (Settings >
 *   Order notifications); no other email is sent, as BigCommerce.
 *
 * Messages are BigCommerce's.
 */
final class TrackingNumberImportRowWriter
{
    public const MISSING_TRACKING = 'Missing tracking number';
    public const INVALID_ORDER = 'Invalid order number or order is digital only';
    public const INVALID_CARRIER = "Invalid Tracking Carrier. Please check tracking carrier list or enter empty string ''.";
    public const CARRIER_CHANGED = 'Tracking Carrier is not same as existing shipping provider. Please re-create shipment to update tracking carrier.';
    public const DUPLICATE = 'Tracking details already exist for this order.';

    /** Row outcome actions, counted by the import. */
    public const ACTION_SHIPMENT_CREATED = 'shipmentCreated';
    public const ACTION_TRACKING_OVERRIDDEN = 'trackingOverridden';

    private OrderFulfillment $fulfillment;
    private StoreLocalization $localization;

    /**
     * @param  array{fieldMap: array<string, int|null>, statusToSet: ?string, overrideExisting: bool, fieldSeparator?: string}  $options
     */
    public function __construct(private int $storeId, private array $options)
    {
        $this->fulfillment = app(OrderFulfillment::class);
        $this->localization = app(StoreLocalization::class);
    }

    /**
     * @param  array<int, mixed>  $cells  the row, by column index
     * @param  bool  $writtenBefore  an earlier run of this chunk imported the row
     * @return array{outcome: string, action: ?string, error: ?string, warnings: array<int, string>, details: array<string, string>}
     */
    public function write(array $cells, bool $writtenBefore = false): array
    {
        $orderNumber = $this->cell($cells, 'orderNumber');
        $trackingNumber = $this->cell($cells, 'trackingNumber');
        $details = [
            'line'           => implode($this->options['fieldSeparator'] ?? ',', array_map(fn ($value) => $this->text($value), $cells)),
            'orderNumber'    => $orderNumber,
            'trackingNumber' => $trackingNumber,
        ];

        if ($writtenBefore) {
            return $this->result('imported', null, null, $details);
        }
        if ($trackingNumber === '') {
            return $this->result('failed', null, self::MISSING_TRACKING, $details);
        }
        if (mb_strlen($trackingNumber) > 255) {
            return $this->result('failed', null, 'The tracking number can be at most 255 characters.', $details);
        }

        $carrier = TrackingCarriers::normalize($this->cell($cells, 'trackingCarrier'));
        if ($carrier === null) {
            return $this->result('failed', null, self::INVALID_CARRIER, $details);
        }

        $orderId = $this->orderId($orderNumber);
        if ($orderId === null) {
            return $this->result('failed', null, self::INVALID_ORDER, $details);
        }

        [$result, $order, $previousStatus, $shipment] = DB::connection('tenant')->transaction(
            fn () => $this->apply($orderId, $trackingNumber, $carrier, $details)
        );

        if ($order !== null) {
            $this->afterCommit($order, $previousStatus, $shipment);
        }

        return $result;
    }

    /** @return array{0: array, 1: ?Order, 2: ?string, 3: ?Shipment} */
    private function apply(int $orderId, string $trackingNumber, string $carrier, array $details): array
    {
        // Locked, so a running "Ship items" cannot ship the same units.
        $order = Order::with('customer')->whereKey($orderId)->lockForUpdate()->first();
        if ($order === null || $this->isDigitalOnly($order)) {
            return [$this->result('failed', null, self::INVALID_ORDER, $details), null, null, null];
        }

        $progress = $this->fulfillment->progress($order);
        $statusToSet = $this->options['statusToSet'] ?? null;

        if ($progress['totalRemaining'] > 0) {
            if (!$this->fulfillment->canShip($order, $progress)) {
                return [$this->result('failed', null, 'Orders with the status "' . $order->status . '" cannot be shipped.', $details), null, null, null];
            }

            $shipment = $this->createShipments($order, $progress, $trackingNumber, $carrier);
            $previousStatus = $this->updateOrder($order, $trackingNumber, $carrier, $statusToSet, true);

            return [$this->result('imported', self::ACTION_SHIPMENT_CREATED, null, $details), $order, $previousStatus, $shipment];
        }

        if ($progress['totalOrdered'] === 0 || !$progress['hasShipment']) {
            return [$this->result('failed', null, self::INVALID_ORDER, $details), null, null, null];
        }

        if (!($this->options['overrideExisting'] ?? false)) {
            return [$this->result('skipped', null, self::DUPLICATE, $details), null, null, null];
        }

        // Override: every shipment of the order gets the new number. A
        // different carrier needs a new shipment, as in BigCommerce.
        $shipments = $order->shipments;
        if ($carrier !== '' && $shipments->contains(fn ($shipment) => !in_array(mb_strtolower(trim((string) $shipment->tracking_carrie)), ['', $carrier], true))) {
            return [$this->result('failed', null, self::CARRIER_CHANGED, $details), null, null, null];
        }

        foreach ($shipments as $shipment) {
            $shipment->tracking_number = $trackingNumber;
            if ($carrier !== '') {
                $shipment->tracking_carrie = $carrier;
                $shipment->shipped_by = $shipment->shipped_by ?: TrackingCarriers::name($carrier);
            }
            if ($shipment->isDirty()) {
                $shipment->save();
                OrderTimeline::addEvent($order->id, $this->storeId, 'tracking_updated', 'Tracking information updated', array_filter([
                    'tracking_number'  => $shipment->tracking_number,
                    'tracking_carrier' => $shipment->tracking_carrie,
                    'shipping_method'  => ShippingMethodLabel::for($shipment->shipping_method, $order),
                    'shipped_to'       => $shipment->shipped_to,
                    'source'           => 'Tracking number import',
                ], fn ($value) => $value !== null && $value !== ''), 'shipping');
            }
        }
        $previousStatus = $this->updateOrder($order, $trackingNumber, $carrier, $statusToSet, false);

        return [$this->result('imported', self::ACTION_TRACKING_OVERRIDDEN, null, $details), $order, $previousStatus, null];
    }

    /**
     * Everything left to ship: one shipment, or one per address of a
     * multi-address order (each address is shipped on its own).
     */
    private function createShipments(Order $order, array $progress, string $trackingNumber, string $carrier): Shipment
    {
        $consignments = $order->is_multi_address && OrderConsignment::installed()
            ? $order->consignments()->get()
            : collect();
        $shipment = null;
        foreach ($consignments as $consignment) {
            $addressProgress = $this->fulfillment->progress($order, (int) $consignment->id);
            if ($addressProgress['totalRemaining'] > 0) {
                $shipment = $this->createShipment($order, $addressProgress, $trackingNumber, $carrier, $consignment);
            }
        }

        return $shipment ?? $this->createShipment($order, $progress, $trackingNumber, $carrier);
    }

    /** A shipment of every unit left, as "Ship items" with nothing chosen. */
    private function createShipment(Order $order, array $progress, string $trackingNumber, string $carrier, ?OrderConsignment $consignment = null): Shipment
    {
        $quantities = array_filter($progress['remaining']);
        $billing = $order->billingInformation;

        $shipment = Shipment::create([
            'order_id'        => $order->id,
            'store_id'        => $this->storeId,
            'shipped_to'      => trim($consignment?->first_name . ' ' . $consignment?->last_name)
                ?: trim(optional($order->customer)->first_name . ' ' . optional($order->customer)->last_name)
                ?: trim(optional($billing)->first_name . ' ' . optional($billing)->last_name)
                ?: 'Unknown',
            'date_shipped'    => $this->localization->today($this->storeId),
            'shipping_method' => $consignment ? $consignment->shipping_method : $billing?->shipping_method,
            'tracking_carrie' => $carrier !== '' ? $carrier : null,
            'shipped_by'      => TrackingCarriers::name($carrier),
            'tracking_number' => $trackingNumber,
        ] + ($consignment ? ['consignment_id' => $consignment->id] : []));
        $this->fulfillment->saveItems($shipment, $quantities);
        $order->unsetRelation('shipments');

        $items = OrderFulfillment::describe($shipment, $order);

        OrderTimeline::addEvent($order->id, $this->storeId, 'shipment_created', 'Shipment created', array_filter([
            'items'            => $items,
            'tracking_number'  => $shipment->tracking_number,
            'tracking_carrier' => $shipment->tracking_carrie,
            'shipping_method'  => ShippingMethodLabel::for($shipment->shipping_method, $order),
            'shipped_by'       => $shipment->shipped_by,
            'shipped_to'       => $shipment->shipped_to,
            'date_shipped'     => $shipment->date_shipped,
            'source'           => 'Tracking number import',
        ], fn ($value) => $value !== null && $value !== ''), 'shipping');

        return $shipment;
    }

    /** Tracking fields and status of the order; returns the status before. */
    private function updateOrder(Order $order, string $trackingNumber, string $carrier, ?string $statusToSet, bool $shipped): ?string
    {
        $previousStatus = $order->status;

        $order->tracking_number = $trackingNumber;
        if ($carrier !== '') {
            $order->tracking_carrier_code = $carrier;
            $order->tracking_carrier_name = TrackingCarriers::name($carrier);
        }
        if ($shipped) {
            // Start of the ship date in the store's time zone, as "Ship items".
            $order->shipped_at = $this->localization->dayRangeUtc($this->localization->today($this->storeId), $this->storeId)[0] ?? now();
        }
        if ($statusToSet !== null && $statusToSet !== '') {
            $order->status = $statusToSet;
        }
        $order->save(); // a changed status emails the customer (OrderStatusNotificationObserver)

        return $previousStatus;
    }

    private function afterCommit(Order $order, ?string $previousStatus, ?Shipment $shipment): void
    {
        if ((string) $order->status === (string) $previousStatus) {
            return;
        }

        OrderTimeline::addEvent($order->id, $this->storeId, 'status_changed', 'Order status changed', [
            'previous_status' => $previousStatus,
            'new_status'      => $order->status,
        ], 'dot');

        // Stores without notification settings: the email "Ship items" sends.
        app(OrderStatusNotificationService::class)->sendLegacyStatusEmail($order, $previousStatus);
    }

    /** A placed order of the store, by order number ("#123" is 123). */
    private function orderId(string $orderNumber): ?int
    {
        $orderNumber = ltrim($orderNumber, '#');
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            return null;
        }

        $id = Order::where('store_id', $this->storeId)->whereOrderNumber($orderNumber)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /** Every product of the order is digital: nothing to ship. */
    private function isDigitalOnly(Order $order): bool
    {
        $order->loadMissing('items.product');
        if ($order->items->isEmpty()) {
            return false;
        }

        return $order->items->every(fn ($item) => ($item->product->product_type ?? null) === 'digital');
    }

    private function cell(array $cells, string $field): string
    {
        $index = $this->options['fieldMap'][$field] ?? null;

        return $index === null ? '' : $this->text($cells[$index] ?? null);
    }

    /** A cell as text: 1234.0 from a spreadsheet is "1234". */
    private function text(mixed $value): string
    {
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    private function result(string $outcome, ?string $action, ?string $error, array $details): array
    {
        return ['outcome' => $outcome, 'action' => $action, 'error' => $error, 'warnings' => [], 'details' => $details];
    }
}
