<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderCalculation;
use RuntimeException;

/**
 * The order_calculations row of a placed order.
 *
 * order_calculations.order_id holds the public order number (never
 * orders.id) and store_id the operational store ID (stores.legacy_store_id).
 * place-order records it inside its checkout transaction, so the row exists
 * exactly when the order does: it is rolled back with a failed checkout and
 * committed with a placed one.
 */
class OrderCalculationRecorder
{
    /**
     * Create the row, or refresh the existing one, so a placed order has
     * exactly one row (the order number key is unique per store).
     *
     * @param array $values currency_id, amount_decimal, amount_cents, shipping_cost,
     *                      manual_discount, converted_coupon_discount, currency,
     *                      coupon, matched_rate, items, payload
     */
    public function recordPlacedOrder(Order $order, int $storeId, array $values): OrderCalculation
    {
        $orderNumber = trim((string) $order->order_number);
        if ($orderNumber === '' || !ctype_digit($orderNumber) || $storeId < 1) {
            throw new RuntimeException('A placed order needs a numeric order number and a store ID for its calculation.');
        }

        $values = array_intersect_key($values, array_flip([
            'currency_id', 'amount_decimal', 'amount_cents', 'shipping_cost', 'manual_discount',
            'converted_coupon_discount', 'currency', 'coupon', 'matched_rate', 'items', 'payload',
        ]));

        $existing = self::forOrderNumber($orderNumber, $storeId)->lockForUpdate()->first();
        if ($existing) {
            $existing->fill($values)->save();

            return $existing;
        }

        return OrderCalculation::create(['order_id' => $orderNumber, 'store_id' => $storeId] + $values);
    }

    /** Rows of one order number in one store, newest first. */
    public static function forOrderNumber(string $orderNumber, int $storeId)
    {
        return OrderCalculation::query()
            ->where('order_id', $orderNumber)
            ->where('store_id', $storeId)
            ->orderByDesc('id');
    }

    /**
     * The key order_calculations.order_id and orders.order_number share:
     * order_id is an integer column, so "0004" is stored and read as 4.
     */
    public static function orderNumberKey(mixed $orderNumber): ?string
    {
        $orderNumber = trim((string) $orderNumber);
        if ($orderNumber === '' || !ctype_digit($orderNumber)) {
            return null;
        }
        $key = ltrim($orderNumber, '0');

        return $key === '' ? '0' : $key;
    }
}
