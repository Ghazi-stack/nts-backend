<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\OrderConsignment;
use App\Models\Shipment;
use App\Support\OrderMoney;
use App\Support\OrderShippingCharges;
use App\Support\StoreFormat;
use App\Support\StorefrontOrderAccess;
use Illuminate\Http\Request;

/**
 * The compact shipment view of the dashboard "Shipments #N" popup
 * (GET /api/dashboard/shipments/shipment-by-order without order_id):
 * the shipment's dates, the order's billing address, the shipped address
 * as one consignment object and that address's products.
 *
 * A multi-address order: the shipment's consignment. A single-address
 * order: the same consignment shape, built from the order's
 * billingInformation (its shipping address), its shipping charges and all
 * its items, with id null.
 */
class ShipmentDetailResource
{
    public static function make(Shipment $shipment, Request $request): array
    {
        $order = $shipment->order;
        $orderArray = (new OrderResource($order))->resolve($request);
        $decimals = OrderMoney::decimalsFor($order);

        $consignmentId = $shipment->consignment_id ?? null;
        $consignment = null;
        if ($consignmentId && (bool) $order->is_multi_address) {
            $consignment = collect($orderArray['consignments'] ?? [])
                ->first(fn ($row) => (int) ($row['id'] ?? 0) === (int) $consignmentId);
        }

        $items = $order->items;
        if ($consignment) {
            $items = $items->where('consignment_id', (int) $consignmentId)->values();
        }

        return [
            'shipmentId'           => $shipment->id,
            'consignmentId'        => $consignment ? (int) $consignmentId : null,
            'orderId'              => $order->public_id,
            'customerId'           => $order->customer_id !== null ? (int) $order->customer_id : null,
            'orderDate'            => StorefrontOrderAccess::iso($order->created_at),
            'createdAt'            => StoreFormat::date($shipment->created_at, $shipment->store_id),
            'createdAtIso'         => StorefrontOrderAccess::iso($shipment->created_at),
            'dateShipped'          => $shipment->date_shipped,
            'dateShippedFormatted' => StoreFormat::calendarDate($shipment->date_shipped, $shipment->store_id),

            'billingAddress' => $orderArray['billingAddress'] ?? null,

            'consignment' => $consignment
                ? self::multiAddressConsignment($consignment, $order, (int) $consignmentId, $decimals)
                : self::singleAddressConsignment($order, $shipment, $items, $decimals),

            // What this shipment holds (an order or address can ship in parts).
            'products' => self::products($orderArray['products'] ?? [], \App\Services\OrderFulfillment::shipmentLines($shipment, $order->items)),
        ];
    }

    /**
     * The order resource's consignment without its shippingRate object;
     * shippingCharge / handlingFee / showHandlingFeeSeparately are always set.
     */
    private static function multiAddressConsignment(array $consignment, Order $order, int $consignmentId, int $decimals): array
    {
        $model = OrderConsignment::where('order_id', $order->id)->find($consignmentId);
        $charges = $model
            ? OrderShippingCharges::forConsignment($model, $decimals)
            : ['shippingCharge' => null, 'handlingFee' => null, 'showHandlingFeeSeparately' => false];

        $result = [];
        foreach ($consignment as $key => $value) {
            if (in_array($key, ['shippingRate', 'handlingFee', 'showHandlingFeeSeparately'], true)) {
                continue;
            }
            $result[$key] = $value;
            if ($key === 'shippingCost') {
                $result['shippingCharge'] = $charges['shippingCharge'];
                $result['handlingFee'] = $charges['handlingFee'];
                $result['showHandlingFeeSeparately'] = (bool) $charges['showHandlingFeeSeparately'];
            }
        }

        return $result;
    }

    /** A single-address order as one consignment (billingInformation holds its shipping address). */
    private static function singleAddressConsignment(Order $order, Shipment $shipment, $items, int $decimals): array
    {
        $info = $order->billingInformation;
        $shippingData = $info?->shipping_data;
        $shippingData = is_array($shippingData) ? $shippingData : [];
        $charges = OrderShippingCharges::for($order);

        $shipments = Shipment::where('order_id', $order->id)
            ->orderBy('id')
            ->get(['id', 'shipped_to', 'date_shipped', 'shipping_method', 'tracking_carrie', 'tracking_number']);

        return [
            'id'        => null,
            'sequence'  => 1,
            'isShipped' => $shipments->isNotEmpty(),
            'shipments' => $shipments->map(fn ($row) => [
                'id'              => $row->id,
                'shippedTo'       => $row->shipped_to,
                'dateShipped'     => $row->date_shipped,
                'shippingMethod'  => $row->shipping_method,
                'trackingCarrier' => $row->tracking_carrie,
                'trackingNumber'  => $row->tracking_number,
            ])->all(),
            'shippingAddress' => [
                'firstName'    => $info?->first_name,
                'lastName'     => $info?->last_name,
                'companyName'  => $info?->company_name,
                'email'        => $info?->email,
                'phone'        => $info?->phone,
                'addressLine1' => $info?->address_line_1,
                'addressLine2' => $info?->address_line_2,
                'city'         => $info?->city,
                'state'        => $info?->state,
                'zip'          => $info?->zip,
                'country'      => $info?->country,
            ],
            'shippingMethod'   => $info?->shipping_method ?? $order->shipping_method,
            'shippingProvider' => $order->shipping_provider ?? ($shippingData['method_type'] ?? null),
            'shippingMethodId' => isset($shippingData['method_id']) ? (int) $shippingData['method_id'] : null,
            'serviceType'      => $shippingData['service_type'] ?? null,
            'shippingCost'     => $order->shipping_cost !== null ? round((float) $order->shipping_cost, $decimals) : null,
            'shippingCharge'   => $charges['shippingCharge'],
            'handlingFee'      => $charges['handlingFee'],
            'showHandlingFeeSeparately' => (bool) $charges['showHandlingFeeSeparately'],
            'itemCount' => (int) $items->sum('quantity'),
            'subtotal'  => round((float) $items->sum(fn ($item) => (float) $item->price * (int) $item->quantity), $decimals),
            'items'     => $items->map(fn ($item) => [
                'orderItemId' => $item->id,
                'productId'   => $item->product_id,
                'name'        => $item->displayName() ?: null,
                'sku'         => $item->displaySku(),
                'isCustom'    => $item->isCustomLine(),
                'quantity'    => (int) $item->quantity,
                'price'       => round((float) $item->price, $decimals),
                'total'       => round((float) $item->price * (int) $item->quantity, $decimals),
            ])->values()->all(),
        ];
    }

    /** The shipped address's products with only the popup's fields. */
    private static function products($orderProducts, $lines): array
    {
        $quantities = $lines->mapWithKeys(fn ($line) => [(int) $line['item']->id => $line['quantity']])->all();

        return collect($orderProducts)
            ->map(fn ($row) => is_array($row) ? $row : (array) $row)
            ->filter(fn ($row) => isset($quantities[(int) ($row['orderItemId'] ?? 0)]))
            ->map(fn ($row) => [
                'id'          => $row['id'] ?? null,
                'orderItemId' => $row['orderItemId'] ?? null,
                'isCustom'    => (bool) ($row['isCustom'] ?? false),
                'name'        => $row['name'] ?? null,
                'slug'        => $row['slug'] ?? null,
                'sku'         => $row['sku'] ?? null,
                'quantity'    => $quantities[(int) $row['orderItemId']],
                'price'       => $row['price'] ?? null,
                'retailPrice' => $row['retailPrice'] ?? null,
                'msrp'        => $row['msrp'] ?? null,
                'pageTitle'   => $row['pageTitle'] ?? null,
                'productUrl'  => $row['productUrl'] ?? null,
            ])
            ->values()
            ->all();
    }
}
