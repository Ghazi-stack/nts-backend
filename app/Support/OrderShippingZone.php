<?php

namespace App\Support;

use App\Models\ShippingMethod;

/** The shipping zone an order was quoted from, by the rate saved with it. */
class OrderShippingZone
{
    /**
     * The zone's current name; null for custom shipping, orders without a
     * saved rate, and a method or zone deleted since.
     */
    public static function nameFor(mixed $order): ?string
    {
        $rate = data_get($order, 'billingInformation.shipping_data');
        $rate = is_string($rate) ? json_decode($rate, true) : $rate;
        $methodId = is_array($rate) ? (int) ($rate['method_id'] ?? 0) : 0;
        $storeId = (int) data_get($order, 'store_id');
        if ($methodId <= 0 || $storeId <= 0) {
            return null;
        }

        // One query per store and request, also for a page of orders.
        $attribute = 'orderShippingZoneNames.' . $storeId;
        $names = request()->attributes->get($attribute);
        if ($names === null) {
            try {
                $names = ShippingMethod::query()
                    ->join('shipping_zones', 'shipping_zones.id', '=', 'shipping_methods.shipping_zone_id')
                    ->where('shipping_zones.store_id', $storeId)
                    ->pluck('shipping_zones.name', 'shipping_methods.id')
                    ->all();
            } catch (\Illuminate\Database\QueryException) {
                $names = [];
            }
            request()->attributes->set($attribute, $names);
        }

        return $names[$methodId] ?? null;
    }
}
