<?php

namespace App\Support;

use App\Models\CouponCode;
use App\Models\Order;
use App\Models\OrderCalculation;
use App\Services\OrderCalculationRecorder;
use Illuminate\Support\Collection;

/**
 * shippingCostAfterDiscount for placed orders on the storefront: the shipping
 * after a shipping_discount / free_shipping coupon (0 with free shipping).
 * shippingCost, discountAmount and total_amount are returned unchanged.
 *
 * A shipping coupon gives no product discount (CouponDiscountCalculator), so
 * its stored discount is all shipping, never more than the shipping cost.
 * The coupon type is the one recorded when the order was placed
 * (order_calculations.coupon), else the coupon's current type.
 */
final class OrderCouponShipping
{
    public const SHIPPING_TYPES = ['shipping_discount', 'free_shipping'];

    /**
     * shippingCostAfterDiscount: the shipping after a shipping coupon, in the
     * stored string format ("45.000000"); the stored shipping otherwise.
     */
    public static function afterDiscount(Order $order, ?string $couponType): ?string
    {
        if ($order->shipping_cost === null) {
            return null;
        }

        return number_format(
            max(0.0, (float) $order->shipping_cost - self::shippingPart($order, $couponType)),
            6, '.', ''
        );
    }

    /**
     * shippingCostAfterDiscount of one order, looking up its coupon type
     * unless a list already set it (coupon_type_for_shipping, see couponTypes).
     */
    public static function afterDiscountFor(mixed $order): ?string
    {
        if (!$order instanceof Order || $order->shipping_cost === null) {
            return null;
        }

        return number_format(max(0.0, (float) $order->shipping_cost - self::shippingPartFor($order)), 6, '.', '');
    }

    /**
     * Emails and invoices: the shipping coupon's part of one order (0 when
     * none, or for anything that is not an Order model). They show
     * "Shipping After Discount" (shipping minus this) only when it is above 0.
     */
    public static function shippingPartFor(mixed $order): float
    {
        if (!$order instanceof Order || $order->is_draft || empty($order->coupon_code)) {
            return 0.0;
        }

        return self::shippingPart($order, self::couponTypeFor($order));
    }

    /**
     * couponType key: the applied coupon's discount type (the dashboard radio
     * button value, e.g. shipping_discount), as order-calculate returns it in
     * coupon.discountType. Null without a coupon, for anything that is not an
     * Order model, or when the lookup fails (never breaks a response).
     */
    public static function couponTypeFor(mixed $order): ?string
    {
        if (!$order instanceof Order || empty($order->coupon_code)) {
            return null;
        }

        // Set by preloadCouponTypes ('' = looked up, none found).
        $preloaded = $order->getAttribute('coupon_type_for_shipping');
        if ($preloaded !== null) {
            return $preloaded === '' ? null : (string) $preloaded;
        }

        try {
            return self::couponType($order, (int) $order->store_id);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Sets coupon_type_for_shipping on each order of a list (two queries). */
    public static function preloadCouponTypes(Collection $orders, int $storeId): void
    {
        $types = self::couponTypes($orders, $storeId);
        foreach ($orders as $order) {
            if (array_key_exists($order->id, $types)) {
                // '' when none was found, so no per-order lookup follows.
                $order->setAttribute('coupon_type_for_shipping', $types[$order->id] ?? '');
            }
        }
    }

    /** Response keys for one order: shippingCostAfterDiscount and couponType. */
    public static function display(Order $order, ?string $couponType): array
    {
        return [
            'shippingCostAfterDiscount' => self::afterDiscount($order, $couponType),
            'couponType'                => empty($order->coupon_code) ? null : $couponType,
        ];
    }

    /** The part of the order's coupon discount that is off shipping. */
    public static function shippingPart(Order $order, ?string $couponType): float
    {
        // Drafts keep their stored values (quotes and draft checkout read them).
        if ($order->is_draft || empty($order->coupon_code) || !in_array($couponType, self::SHIPPING_TYPES, true)) {
            return 0.0;
        }

        return min(max(0.0, (float) $order->discountAmount), max(0.0, (float) $order->shipping_cost));
    }

    /**
     * Coupon type per order id for orders of one store (two queries).
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, string|null>
     */
    public static function couponTypes(Collection $orders, int $storeId): array
    {
        // Drafts too (for couponType); shippingPart() still ignores them.
        $withCoupon = $orders->filter(fn ($order) => !empty($order->coupon_code));
        if ($withCoupon->isEmpty()) {
            return [];
        }

        // Type recorded when the order was placed (latest row per order number).
        $keys = $withCoupon
            ->map(fn ($order) => OrderCalculationRecorder::orderNumberKey($order->order_number))
            ->filter()
            ->unique()
            ->values();
        $recorded = [];
        if ($keys->isNotEmpty()) {
            OrderCalculation::query()
                ->where('store_id', $storeId)
                ->whereIn('order_id', $keys->all())
                ->orderByDesc('id')
                ->get(['id', 'order_id', 'coupon'])
                ->each(function ($row) use (&$recorded) {
                    $key = (string) $row->order_id;
                    if (!array_key_exists($key, $recorded)) {
                        $recorded[$key] = is_array($row->coupon) ? ($row->coupon['discountType'] ?? null) : null;
                    }
                });
        }

        // Current type, for orders without a recorded one.
        $current = CouponCode::query()
            ->where('store_id', $storeId)
            ->whereIn('couponCode', $withCoupon->pluck('coupon_code')->unique()->values()->all())
            ->pluck('discountType', 'couponCode')
            ->all();

        $types = [];
        foreach ($withCoupon as $order) {
            $key = OrderCalculationRecorder::orderNumberKey($order->order_number);
            $types[$order->id] = ($key !== null ? ($recorded[$key] ?? null) : null)
                ?? ($current[$order->coupon_code] ?? null);
        }

        return $types;
    }

    /** Coupon type of one order. */
    public static function couponType(Order $order, int $storeId): ?string
    {
        return self::couponTypes(collect([$order]), $storeId)[$order->id] ?? null;
    }
}
