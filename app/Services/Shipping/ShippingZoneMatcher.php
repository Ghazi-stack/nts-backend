<?php

namespace App\Services\Shipping;

use App\Models\ShippingZone;
use App\Services\CouponDiscountCalculator;

/**
 * Picks the shipping zone for an address, BigCommerce style.
 *
 * Priority: ZIP/Postcode → State/Province → Country → Rest of World.
 * Only the single most specific enabled zone is returned; its methods are
 * the only ones offered (methods are never inherited from broader zones).
 * A matching zone without active methods therefore blocks shipping to
 * that area. Disabled zones are ignored, as if they did not exist.
 *
 * Ties inside the same level (overlapping ZIP patterns, or legacy rows
 * that overlap) are resolved by pattern specificity (exact postcode >
 * range > wildcard with more fixed characters), then by sort_order, then
 * by the lowest id, so the result is deterministic.
 */
class ShippingZoneMatcher
{
    public const LEVELS = [
        ShippingZone::MATCH_ZIP           => 4,
        ShippingZone::MATCH_STATE         => 3,
        ShippingZone::MATCH_COUNTRY       => 2,
        ShippingZone::MATCH_REST_OF_WORLD => 1,
    ];

    /**
     * @param int|string|null $storeId tenant store id (current_store_id()); required
     */
    /** @var array<string, \Illuminate\Support\Collection> */
    private array $zones = [];

    private bool $rememberZones = false;

    /** Cache active zones (inside one quote scope); off forgets them. */
    public function rememberZones(bool $remember): void
    {
        $this->rememberZones = $remember;
        if (!$remember) {
            $this->zones = [];
        }
    }

    public function match($storeId, ?string $countryCode, ?string $state = null, ?string $postalCode = null): ?ShippingZone
    {
        if ($storeId === null || $storeId === '') {
            return null;
        }

        $country = CouponDiscountCalculator::countryCode($countryCode);
        if ($country === null) {
            return null;
        }

        $state  = CouponDiscountCalculator::normalizeState($state);
        $postal = CouponDiscountCalculator::normalizePostalCode($postalCode);

        // Active zones of the store: read once per quote scope, else every time.
        $zones = $this->zones[(string) $storeId] ?? ShippingZone::query()
            ->where('store_id', $storeId)
            ->active()
            ->get();
        if ($this->rememberZones) {
            $this->zones[(string) $storeId] = $zones;
        }

        $best    = null;
        $bestKey = null;

        foreach ($zones as $zone) {
            $score = $zone->matchScore($country, $state, $postal);
            if ($score === null) {
                continue;
            }

            $key = [
                self::LEVELS[$zone->matchType()],
                $score,
                -1 * (int) $zone->sort_order,
                -1 * (int) $zone->id,
            ];

            if ($bestKey === null || $key > $bestKey) {
                $best    = $zone;
                $bestKey = $key;
            }
        }

        return $best;
    }
}
