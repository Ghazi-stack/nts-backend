<?php

namespace App\Services\Shipping;

use App\Models\ShippingMethod;
use App\Models\ShippingSetting;
use App\Models\ShippingZone;

/**
 * Countries of the storefront shipping address dropdown, following the
 * store's country_list_strategy. Zones and methods are read from the store's
 * configuration only; no carrier is asked for rates.
 */
class ShippingCountryListService
{
    public function __construct(private CountryStateProvider $provider) {}

    /** @return list<array{label: string, value: string}> in the package's order */
    public function forStore(int $storeId): array
    {
        $countries = $this->provider->countries();

        if (ShippingSetting::countryListStrategy($storeId) === ShippingSetting::DISPLAY_ALL_COUNTRIES) {
            return $countries;
        }

        $shippable = $this->shippableCountryCodes($storeId);
        if ($shippable === null) {
            return $countries;
        }

        return array_values(array_filter($countries, fn (array $country) => isset($shippable[$country['value']])));
    }

    /**
     * Country codes (as keys) covered by an active zone with at least one
     * available method. Null means every country: an active Rest of World
     * zone has an available method.
     *
     * A state or ZIP zone makes its country available: the dropdown is
     * filled before the shopper enters a state or postcode.
     *
     * @return array<string, true>|null
     */
    private function shippableCountryCodes(int $storeId): ?array
    {
        $zones = ShippingZone::query()
            ->forStore($storeId)
            ->active()
            ->with(['activeShippingMethods' => fn ($query) => $query->where('store_id', $storeId)->with('fedexConfiguration')])
            ->get()
            ->filter(fn (ShippingZone $zone) => $zone->activeShippingMethods->contains(
                fn (ShippingMethod $method) => $this->isAvailable($method)
            ));

        $codes = [];
        foreach ($zones as $zone) {
            if ($zone->matchType() === ShippingZone::MATCH_REST_OF_WORLD) {
                return null;
            }
            foreach ($zone->locations() as $location) {
                $codes[strtoupper(trim((string) $location['countryCode']))] = true;
            }
        }

        return $codes;
    }

    /**
     * Whether checkout can offer this enabled method at all, as in
     * ShippingRateService: a FedEx method needs a connected account.
     * Conditions on the order (minimum subtotal, weight ranges) are not
     * known here and stay with the rate quote.
     */
    private function isAvailable(ShippingMethod $method): bool
    {
        return !$method->isFedexRealtime() || (bool) $method->fedexConfiguration?->is_connected;
    }
}
