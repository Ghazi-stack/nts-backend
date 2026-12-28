<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderConsignment;

/**
 * Writes the consignments of a multi-address order (ISSUE-000209/210): one
 * order, one consignment per shipping address, as BigCommerce does. Shared
 * by the storefront checkout and the dashboard order endpoints.
 *
 * A destination is an array with the address in camelCase (firstName,
 * lastName, companyName, email, phone, addressLine1, addressLine2, city,
 * state, zip, country) and its shipping: shippingMethod (label),
 * shippingProvider, shippingMethodId, serviceType, shippingCost and
 * shippingData (the quoted rate snapshot).
 */
class OrderConsignmentWriter
{
    /**
     * Marks the order as multi-address and creates its consignments, in the
     * destinations' order (sequence 1, 2, ...).
     *
     * @param  array<int|string, array>  $destinations
     * @return array<int|string, OrderConsignment> keyed like $destinations
     */
    public function create(Order $order, int $storeId, array $destinations): array
    {
        $order->forceFill(['is_multi_address' => true])->save();

        $consignments = [];
        $sequence = 0;
        foreach ($destinations as $key => $destination) {
            $sequence++;
            $consignments[$key] = OrderConsignment::create([
                'store_id' => $storeId,
                'order_id' => $order->id,
                'sequence' => $sequence,
            ] + self::columns($destination));
        }

        return $consignments;
    }

    /**
     * Order edit: the order's consignments become $destinations, in their
     * order (sequence 1, 2, ...). A destination with a consignmentId updates
     * that consignment; one without creates a new consignment; every other
     * consignment of the order is deleted. The caller checks that the ids
     * belong to the order and that no shipped consignment is deleted.
     *
     * @param  array<int|string, array>  $destinations  as create(), plus an optional consignmentId
     * @return array<int|string, OrderConsignment> keyed like $destinations
     */
    public function sync(Order $order, int $storeId, array $destinations): array
    {
        $order->forceFill(['is_multi_address' => true])->save();

        $existing = OrderConsignment::where('order_id', $order->id)->get()->keyBy('id');
        $consignments = [];
        $sequence = 0;
        foreach ($destinations as $key => $destination) {
            $sequence++;
            $id = (int) ($destination['consignmentId'] ?? 0);
            $attributes = ['sequence' => $sequence] + self::columns($destination);
            if ($id > 0 && $existing->has($id)) {
                $consignment = $existing->get($id);
                $consignment->update($attributes);
            } else {
                $consignment = OrderConsignment::create([
                    'store_id' => $storeId,
                    'order_id' => $order->id,
                ] + $attributes);
            }
            $consignments[$key] = $consignment;
        }

        $keptIds = array_map(fn ($consignment) => $consignment->id, $consignments);
        $removed = $existing->keys()->diff($keptIds)->all();
        if ($removed !== []) {
            OrderConsignment::where('order_id', $order->id)->whereIn('id', $removed)->delete();
        }

        return $consignments;
    }

    /** The consignment columns of a destination (address and shipping). */
    private static function columns(array $destination): array
    {
        return [
            'first_name'         => self::text($destination['firstName'] ?? null),
            'last_name'          => self::text($destination['lastName'] ?? null),
            'company_name'       => self::text($destination['companyName'] ?? null),
            'email'              => self::text($destination['email'] ?? null),
            'phone'              => self::text($destination['phone'] ?? null),
            'address_line_1'     => self::text($destination['addressLine1'] ?? null),
            'address_line_2'     => self::text($destination['addressLine2'] ?? null),
            'city'               => self::text($destination['city'] ?? null),
            'state'              => self::text($destination['state'] ?? null),
            'zip'                => self::text($destination['zip'] ?? null),
            'country'            => self::text($destination['country'] ?? null),
            'shipping_method'    => self::text($destination['shippingMethod'] ?? null),
            'shipping_provider'  => self::text($destination['shippingProvider'] ?? null),
            'shipping_method_id' => is_numeric($destination['shippingMethodId'] ?? null) ? (int) $destination['shippingMethodId'] : null,
            'service_type'       => self::text($destination['serviceType'] ?? null),
            'shipping_cost'      => (float) ($destination['shippingCost'] ?? 0),
            'shipping_data'      => is_array($destination['shippingData'] ?? null) ? $destination['shippingData'] : null,
        ];
    }

    private static function text(mixed $value): ?string
    {
        if (is_array($value) || is_object($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 255);
    }
}
