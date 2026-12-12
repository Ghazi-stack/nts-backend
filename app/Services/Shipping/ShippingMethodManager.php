<?php

namespace App\Services\Shipping;

use App\Models\FedexConfiguration;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use Illuminate\Support\Facades\DB;

/**
 * Lifecycle rules of a zone's shipping methods (BigCommerce-style):
 *
 *  - Every zone has its default methods: the four static types
 *    (free_shipping, flat_rate, flat_rate_weight, pickup_in_store) and one
 *    FedEx real-time method. Defaults are created disabled; FedEx is never
 *    connected here (no configuration row = not connected).
 *  - Free shipping is one per zone.
 *  - flat_rate, flat_rate_weight and pickup_in_store can be duplicated.
 *  - A method can be deleted only while another method of the same required
 *    type remains in its zone (disabled methods count).
 *
 * Every write runs in a transaction that first locks the zone row
 * (SELECT ... FOR UPDATE), so concurrent initialization, creation,
 * duplication or deletion in one zone are serialized: two requests can never
 * both delete "one of the last two" methods of a type, or both create the
 * zone's free shipping method.
 */
class ShippingMethodManager
{
    public const FREE_SHIPPING = 'free_shipping';
    public const FLAT_RATE = 'flat_rate';
    public const SHIP_BY_WEIGHT = 'flat_rate_weight';
    public const PICKUP_IN_STORE = 'pickup_in_store';
    public const FEDEX = 'fedex_realtime';

    /** Types every zone must keep at least one method of. */
    public const REQUIRED_TYPES = [self::FREE_SHIPPING, self::FLAT_RATE, self::SHIP_BY_WEIGHT, self::PICKUP_IN_STORE];

    /** Types that can be duplicated. */
    public const DUPLICABLE_TYPES = [self::FLAT_RATE, self::SHIP_BY_WEIGHT, self::PICKUP_IN_STORE];

    /** Human names used in validation messages. */
    public const TYPE_LABELS = [
        self::FREE_SHIPPING   => 'Free shipping',
        self::FLAT_RATE       => 'Flat rate',
        self::SHIP_BY_WEIGHT  => 'Ship by weight or order total',
        self::PICKUP_IN_STORE => 'Pickup in store',
        self::FEDEX           => 'FedEx',
        'custom_label'        => 'Custom label',
    ];

    /**
     * Creates the zone's missing default methods (never a second one of a
     * type the zone already has). Idempotent.
     *
     * @return int number of methods created
     */
    public function ensureDefaults(ShippingZone $zone): int
    {
        return $this->inZoneLock($zone, function (ShippingZone $zone) {
            $present = ShippingMethod::query()
                ->where('shipping_zone_id', $zone->id)
                ->where('store_id', $zone->store_id)
                ->distinct()
                ->pluck('method_type')
                ->all();

            $created = 0;
            foreach ($this->defaults() as $type => $attributes) {
                if (in_array($type, $present, true)) {
                    continue;
                }
                ShippingMethod::create($attributes + [
                    'store_id'         => $zone->store_id,
                    'shipping_zone_id' => $zone->id,
                    'method_type'      => $type,
                ]);
                $created++;
            }

            return $created;
        });
    }

    /**
     * Creates a method in the zone (dashboard add-method), enforcing the
     * free shipping singleton.
     *
     * @throws ShippingMethodRuleException
     */
    public function create(ShippingZone $zone, array $attributes): ShippingMethod
    {
        return $this->inZoneLock($zone, function (ShippingZone $zone) use ($attributes) {
            if (($attributes['method_type'] ?? null) === self::FREE_SHIPPING && $this->countOfType($zone, self::FREE_SHIPPING) > 0) {
                throw new ShippingMethodRuleException('This zone already has a free shipping method. Edit or enable the existing one.');
            }

            return ShippingMethod::create($attributes + [
                'store_id'         => $zone->store_id,
                'shipping_zone_id' => $zone->id,
            ]);
        });
    }

    /**
     * Independent copy of a flat rate, ship-by-weight or pickup method in
     * the same zone: same settings and enabled state, new id, name
     * "Copy of ...", placed after the zone's last method. Never copies a
     * FedEx configuration.
     *
     * @throws ShippingMethodRuleException
     */
    public function duplicate(ShippingMethod $method): ShippingMethod
    {
        if (!in_array($method->method_type, self::DUPLICABLE_TYPES, true)) {
            throw new ShippingMethodRuleException(sprintf(
                '%s methods cannot be duplicated.',
                self::TYPE_LABELS[$method->method_type] ?? 'These'
            ));
        }

        $zone = $this->zoneOf($method);

        return $this->inZoneLock($zone, function (ShippingZone $zone) use ($method) {
            $source = $this->lockedMethod($zone, (int) $method->id);

            $copy = $source->replicate(['created_at', 'updated_at']);
            $copy->display_name = mb_substr('Copy of ' . $source->display_name, 0, 255);
            $copy->sort_order = (int) ShippingMethod::query()
                ->where('shipping_zone_id', $zone->id)
                ->where('store_id', $zone->store_id)
                ->max('sort_order') + 1;
            $copy->save();

            return $copy->refresh();
        });
    }

    /**
     * Deletes the method unless it is the last one of its required type in
     * its zone. Its FedEx configuration (if any) is removed with it.
     *
     * @throws ShippingMethodRuleException
     */
    public function delete(ShippingMethod $method): void
    {
        $zone = $this->zoneOf($method);

        $this->inZoneLock($zone, function (ShippingZone $zone) use ($method) {
            $method = $this->lockedMethod($zone, (int) $method->id);

            if (in_array($method->method_type, self::REQUIRED_TYPES, true)
                && $this->countOfType($zone, $method->method_type) <= 1) {
                throw new ShippingMethodRuleException(sprintf(
                    'Each shipping zone must keep at least one %s method. Disable it instead, or add another %s method first.',
                    strtolower(self::TYPE_LABELS[$method->method_type]),
                    strtolower(self::TYPE_LABELS[$method->method_type])
                ));
            }

            FedexConfiguration::query()->where('shipping_method_id', $method->id)->delete();
            $method->delete();
            app(\App\Services\FedEx\FedexAccountService::class)->forgetSnapshotMethod($method);
        });
    }

    // ------------------------------------------------------------------

    /** Default methods of a zone, keyed by method type. */
    private function defaults(): array
    {
        return [
            self::FREE_SHIPPING => [
                'display_name'            => 'Free shipping',
                'is_active'               => false,
                'sort_order'              => 1,
                'free_shipping_min_order' => null,
                'custom_description'      => 'Use free shipping to improve checkout conversion, increase average order value and reduce abandoned carts.',
            ],
            self::FLAT_RATE => [
                'display_name'       => 'Flat rate',
                'is_active'          => false,
                'sort_order'         => 2,
                // Not offered until the merchant sets an amount.
                'flat_rate_amount'   => null,
                'flat_rate_type'     => 'per_order',
                'custom_description' => 'Charge a fixed shipping cost per order or per item.',
            ],
            self::SHIP_BY_WEIGHT => [
                'display_name'       => 'Ship by weight or order total',
                'is_active'          => false,
                'sort_order'         => 3,
                'charge_shipping_by' => 'by_weight',
                'rate_display_type'  => 'fixed',
                'ranges'             => [],
                'custom_description' => 'Calculate shipping cost based on order value or the total weight of items.',
            ],
            self::PICKUP_IN_STORE => [
                'display_name'       => 'Pickup in store',
                'is_active'          => false,
                'sort_order'         => 4,
                'custom_description' => 'Let customers collect their order from your store at no shipping cost.',
            ],
            // Real-time carrier: a disabled method with no configuration
            // (not connected) until the merchant connects FedEx.
            self::FEDEX => [
                'display_name' => 'FedEx',
                'is_active'    => false,
                'sort_order'   => 5,
            ],
        ];
    }

    private function countOfType(ShippingZone $zone, string $type): int
    {
        return ShippingMethod::query()
            ->where('shipping_zone_id', $zone->id)
            ->where('store_id', $zone->store_id)
            ->where('method_type', $type)
            ->count();
    }

    /** The method's own zone, in the method's store (never another tenant's). */
    private function zoneOf(ShippingMethod $method): ShippingZone
    {
        $zone = ShippingZone::query()
            ->where('id', $method->shipping_zone_id)
            ->where('store_id', $method->store_id)
            ->first();
        if (!$zone) {
            throw new ShippingMethodRuleException('The shipping method has no shipping zone in this store.', 404);
        }

        return $zone;
    }

    /** Re-reads the method inside the zone lock (it may have just been deleted). */
    private function lockedMethod(ShippingZone $zone, int $methodId): ShippingMethod
    {
        $method = ShippingMethod::query()
            ->where('id', $methodId)
            ->where('shipping_zone_id', $zone->id)
            ->where('store_id', $zone->store_id)
            ->lockForUpdate()
            ->first();
        if (!$method) {
            throw new ShippingMethodRuleException('Shipping method not found.', 404);
        }

        return $method;
    }

    /** Runs $callback in a transaction holding a row lock on the zone. */
    private function inZoneLock(ShippingZone $zone, callable $callback): mixed
    {
        return DB::connection($zone->getConnectionName())->transaction(function () use ($zone, $callback) {
            $locked = ShippingZone::query()
                ->whereKey($zone->id)
                ->where('store_id', $zone->store_id)
                ->lockForUpdate()
                ->first();
            if (!$locked) {
                throw new ShippingMethodRuleException('Shipping zone not found.', 404);
            }

            return $callback($locked);
        });
    }
}
