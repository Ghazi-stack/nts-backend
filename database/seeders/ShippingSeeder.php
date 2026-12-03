<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use App\Models\ShippingZone;
use App\Models\ShippingMethod;
use App\Models\FedexConfiguration;

/**
 * Default shipping setup for one tenant store: a United States zone with
 * its methods and a Rest of the World zone. The pickup/origin address is
 * not seeded; the merchant adds it from the dashboard.
 *
 * Runs against the current `tenant` connection and must receive the tenant
 * store ID (stores.legacy_store_id). Safe to run repeatedly: a store that
 * already has shipping zones keeps its own data; only missing default
 * methods (disabled) are added to its zones.
 *
 * FedEx credentials come from config('services.fedex') (FEDEX_* env values).
 * Without them the FedEx method is created disabled and unconnected, so the
 * merchant can connect it from the dashboard.
 *
 * Usage: php artisan tenants:seed-shipping [--store-hash=...]
 */
class ShippingSeeder extends Seeder
{
    /**
     * @return array{zones: bool, fedex: bool, orphan_zones: int}
     *         What was created for this store (false = skipped, already present).
     */
    public function run(?int $storeId = null): array
    {
        if (!$storeId) {
            throw new \RuntimeException(
                'Tenant store ID is required for shipping seeding.'
            );
        }

        $result = DB::connection('tenant')->transaction(function () use ($storeId) {
            $zonesCreated = $this->seedZones($storeId);

            // Every zone of the store (seeded now or created before default
            // initialization existed) gets its missing default methods,
            // disabled; existing methods are never changed.
            $manager = app(\App\Services\Shipping\ShippingMethodManager::class);
            $defaultMethods = 0;
            foreach (ShippingZone::where('store_id', $storeId)->orderBy('id')->get() as $zone) {
                $defaultMethods += $manager->ensureDefaults($zone);
            }

            return [
                'zones' => $zonesCreated,
                'default_methods' => $defaultMethods,
                'fedex' => $this->fedexCredentials() !== null,
                // Zones without store_id (seeded by the earlier version of this
                // seeder) are invisible to the dashboard and checkout. Reported
                // only; they are never modified here.
                'orphan_zones' => ShippingZone::whereNull('store_id')->count(),
            ];
        });

        $this->command?->info(sprintf(
            'Shipping seed for store %d: zones %s, %d default method(s) added.',
            $storeId,
            $result['zones'] ? 'created' : 'already present (skipped)',
            $result['default_methods']
        ));

        return $result;
    }

    private function seedZones(int $storeId): bool
    {
        // Never add defaults next to zones the merchant (or an import) created.
        if (ShippingZone::where('store_id', $storeId)->exists()) {
            return false;
        }

        // ── Zone 1: United States ──
        $usZone = ShippingZone::create([
            'store_id'   => $storeId,
            'name'       => 'United States',
            'zone_type'  => ShippingZone::TYPE_COUNTRY,
            'countries'  => ['US'],
            'states'     => null,
            'zip_ranges' => null,
            'is_active'  => true,
            'sort_order' => 1,
        ]);

        // Free shipping (disabled by default as per screenshot)
        ShippingMethod::create([
            'store_id'           => $storeId,
            'shipping_zone_id'   => $usZone->id,
            'method_type'        => 'free_shipping',
            'display_name'       => 'Free shipping',
            'is_active'          => false,
            'sort_order'         => 1,
            'custom_description' => 'Use free shipping to improve checkout conversion, increase average order value and reduce abandoned carts.',
            'free_shipping_min_order' => 0.00,
        ]);

        ShippingMethod::create([
            'store_id'           => $storeId,
            'shipping_zone_id'   => $usZone->id,
            'method_type'        => 'flat_rate_weight',
            'display_name'       => 'Flat Rate for under 10 LBS',
            'is_active'          => true,
            'sort_order'         => 3,
            'weight_threshold'   => 10.00,
            'weight_rate_amount' => 10.00,
        ]);

        // Estimated Freight Cost (weight/value based)
        ShippingMethod::create([
            'store_id'           => $storeId,
            'shipping_zone_id'   => $usZone->id,
            'method_type'        => 'flat_rate_weight',
            'display_name'       => 'Estimated Freight Cost',
            'is_active'          => true,
            'sort_order'         => 4,
            'custom_description' => 'Calculate shipping cost based on order value or the total weight of items.',
            'weight_threshold'   => 10.00,
            'weight_rate_amount' => 0.00,
        ]);

        // Flat rate (disabled by default as per screenshot)
        ShippingMethod::create([
            'store_id'           => $storeId,
            'shipping_zone_id'   => $usZone->id,
            'method_type'        => 'flat_rate',
            'display_name'       => 'Flat rate',
            'is_active'          => false,
            'sort_order'         => 5,
            'custom_description' => 'Charge a fixed shipping cost per order or per item.',
            'flat_rate_amount'   => 0.00,
            'flat_rate_type'     => 'per_order',
        ]);

        ShippingMethod::create([
            'store_id'           => $storeId,
            'shipping_zone_id'   => $usZone->id,
            'method_type'        => 'custom_label',
            'display_name'       => 'Ship on my own/company shipping account (mention shipping account on order comments)',
            'is_active'          => true,
            'sort_order'         => 2,
            'custom_description' => 'I will provide the shipping label/others (Mentions the details on below comments box)',
        ]);

        $fedex = $this->fedexCredentials();

        $usFedex = ShippingMethod::create([
            'store_id'         => $storeId,
            'shipping_zone_id' => $usZone->id,
            'method_type'      => 'fedex_realtime',
            'display_name'     => 'FedEx',
            // Without credentials the method stays off until connected.
            'is_active'        => $fedex !== null,
            'sort_order'       => 6,
        ]);

        if ($fedex !== null) {
            FedexConfiguration::create([
                'shipping_method_id'    => $usFedex->id,
                'client_id'             => $fedex['client_id'],
                'client_secret'         => $fedex['client_secret'],
                'account_number'        => $fedex['account_number'],
                'api_base_url'          => $fedex['api_base_url'],
                'display_name'          => 'FedEx',
                'dropoff_type'          => 'DROPOFF_AT_FEDEX_LOCATION',
                'packaging_type'        => 'YOUR_PACKAGING',
                'packing_method'        => 'ALL_IN_ONE',
                'rate_type'             => 'LIST',
                'include_package_value' => true,
                'destination_type'      => 'COMMERCIAL',
                'enabled_services'      => ['FEDEX_2_DAY','FEDEX_EXPRESS_SAVER','FEDEX_GROUND','FIRST_OVERNIGHT','STANDARD_OVERNIGHT','PRIORITY_OVERNIGHT'],
                'is_connected'          => true,
            ]);
        }

        // ── Zone 2: Rest of the World ──
        $rowZone = ShippingZone::create([
            'store_id'   => $storeId,
            'name'       => 'Rest of the World',
            'zone_type'  => ShippingZone::TYPE_REST_OF_WORLD,
            'countries'  => ['*'],
            'states'     => null,
            'zip_ranges' => null,
            'is_active'  => true,
            'sort_order' => 2,
        ]);

        ShippingMethod::create([
            'store_id'           => $storeId,
            'shipping_zone_id'   => $rowZone->id,
            'method_type'        => 'custom_label',
            'display_name'       => 'FedEx - I will provide the shipping label/others',
            'is_active'          => true,
            'sort_order'         => 1,
            'custom_description' => 'I will provide the shipping label/others (Mentions the details on below comments box)',
        ]);

        return true;
    }

    /** FedEx credentials from config, or null when any required value is missing. */
    private function fedexCredentials(): ?array
    {
        $config = (array) config('services.fedex', []);

        foreach (['client_id', 'client_secret', 'account_number'] as $key) {
            if (blank($config[$key] ?? null)) {
                return null;
            }
        }

        return [
            'client_id'      => (string) $config['client_id'],
            'client_secret'  => (string) $config['client_secret'],
            'account_number' => (string) $config['account_number'],
            'api_base_url'   => (string) ($config['api_base_url'] ?? '') ?: 'https://apis-sandbox.fedex.com',
        ];
    }
}
