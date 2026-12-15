<?php

namespace App\Support;

use App\Models\ShippingMethod;

/**
 * Shipping types for the coupon "Limit by shipping" setting (BigCommerce
 * style): the coupon names kinds of shipping, not one zone's method, so a
 * type matches that kind of method in every shipping zone / country.
 *
 * A coupon stores the chosen type keys in coupon_code.allowedShippingMethodIds
 * (JSON). Numeric values there are shipping_methods ids saved before types
 * existed; they keep matching that one method.
 *
 * Keys are stored data: never rename them.
 */
final class CouponShippingTypes
{
    /** Type key => label, in the order the dashboard lists them. */
    public const TYPES = [
        'fedex'               => 'FedEx',
        'ship_by_order_total' => 'Ship by Order Total',
        'ship_by_weight'      => 'Ship by Weight',
        'flat_rate_per_order' => 'Flat Rate Per Order',
        'flat_rate_per_item'  => 'Flat Rate Per Item',
        'pickup_in_store'     => 'Pick Up in Store',
    ];

    /** shipping_methods.method_type of each key. */
    public const METHOD_TYPES = [
        'fedex'               => 'fedex_realtime',
        'ship_by_order_total' => 'flat_rate_weight',
        'ship_by_weight'      => 'flat_rate_weight',
        'flat_rate_per_order' => 'flat_rate',
        'flat_rate_per_item'  => 'flat_rate',
        'pickup_in_store'     => 'pickup_in_store',
    ];

    /** @var array<string, ?string> shipping method id => key (per request) */
    private static array $keysById = [];

    public static function isKey(mixed $value): bool
    {
        return is_string($value) && array_key_exists($value, self::TYPES);
    }

    /** Type key of a shipping method, or null for an unknown method type. */
    public static function keyFor(ShippingMethod $method): ?string
    {
        return match ((string) $method->method_type) {
            'fedex_realtime'   => 'fedex',
            'flat_rate_weight' => $method->getAttribute('charge_shipping_by') === 'by_order_total'
                ? 'ship_by_order_total'
                : 'ship_by_weight',
            'flat_rate'        => $method->getAttribute('flat_rate_type') === 'per_item'
                ? 'flat_rate_per_item'
                : 'flat_rate_per_order',
            'pickup_in_store'  => 'pickup_in_store',
            // Free shipping and custom label are not coupon shipping types
            // (as in BigCommerce): a coupon limited by shipping type does
            // not apply to them.
            default            => null,
        };
    }

    /** Type key of a shipping method id (looked up once per request), or null. */
    public static function keyForId(int $methodId): ?string
    {
        if ($methodId <= 0) {
            return null;
        }
        $cacheKey = (current_store_id() ?? '') . '|' . $methodId;
        if (!array_key_exists($cacheKey, self::$keysById)) {
            $method = ShippingMethod::query()->find($methodId, ['id', 'method_type', 'flat_rate_type', 'charge_shipping_by']);
            self::$keysById[$cacheKey] = $method ? self::keyFor($method) : null;
        }

        return self::$keysById[$cacheKey];
    }

    /**
     * Saved restriction list split into type keys and legacy method ids.
     *
     * @return array{types: string[], ids: int[]}
     */
    public static function split(array $values): array
    {
        $types = [];
        $ids = [];
        foreach ($values as $value) {
            if (self::isKey($value)) {
                $types[] = $value;
            } elseif (is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return ['types' => array_values(array_unique($types)), 'ids' => array_values(array_unique($ids))];
    }

    /** Clear the per-request lookup (tests). */
    public static function flush(): void
    {
        self::$keysById = [];
    }
}
