<?php

namespace App\Services\FedEx;

use App\Models\FedexAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Introduces the one global FedEx account per store on the current tenant
 * connection (tenant migration 2026_12_12_000002).
 *
 * Existing per-zone FedEx credentials are not carried over: they are removed
 * from fedex_configurations, and every store of the tenant gets an empty,
 * disconnected account for the merchant to configure and verify. Until then
 * no FedEx rate is requested (FedexConfiguration reads the account's
 * connection state). Each zone keeps its own FedEx settings and its method's
 * is_active value.
 *
 * Idempotent: an existing account (one the merchant configured) is never
 * changed. Store IDs are the tenant store_id (stores.legacy_store_id).
 */
class FedexAccountMigrator
{
    /** Zone credential columns removed (those present in this tenant schema). */
    private const ZONE_CREDENTIAL_COLUMNS = ['client_id', 'client_secret', 'account_number', 'ws_key', 'ws_password', 'meter_number'];

    /** Tenant tables whose store_id identifies the stores of this tenant. */
    private const STORE_SOURCES = ['shipping_methods', 'shipping_zones', 'store_settings', 'currencies', 'localization_settings'];

    /**
     * @return array{accountsCreated: int, zoneCredentialsCleared: int}
     */
    public function migrate(?int $onlyStoreId = null): array
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('fedex_accounts')) {
            return ['accountsCreated' => 0, 'zoneCredentialsCleared' => 0];
        }

        $storeIds = $onlyStoreId !== null ? collect([$onlyStoreId]) : $this->tenantStoreIds();

        return DB::connection('tenant')->transaction(function () use ($schema, $storeIds, $onlyStoreId) {
            $now = now();
            $created = 0;
            foreach ($storeIds as $storeId) {
                $created += DB::connection('tenant')->table('fedex_accounts')->insertOrIgnore([
                    'store_id' => $storeId,
                    'api_base_url' => FedexAccount::DEFAULT_API_BASE_URL,
                    'is_connected' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $cleared = 0;
            if ($schema->hasTable('fedex_configurations')) {
                $columns = array_values(array_filter(
                    self::ZONE_CREDENTIAL_COLUMNS,
                    fn ($column) => $schema->hasColumn('fedex_configurations', $column)
                ));

                $cleared = DB::connection('tenant')->table('fedex_configurations')
                    ->when($onlyStoreId !== null, fn ($query) => $query->whereIn(
                        'shipping_method_id',
                        DB::connection('tenant')->table('shipping_methods')->where('store_id', $onlyStoreId)->select('id')
                    ))
                    ->where(function ($query) use ($columns) {
                        foreach ($columns as $column) {
                            $query->orWhereNotNull($column);
                        }
                    })
                    ->update(array_fill_keys($columns, null) + ['updated_at' => $now]);
            }

            return ['accountsCreated' => $created, 'zoneCredentialsCleared' => $cleared];
        });
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function tenantStoreIds()
    {
        $schema = Schema::connection('tenant');
        $storeIds = collect();
        foreach (self::STORE_SOURCES as $source) {
            if ($schema->hasTable($source) && $schema->hasColumn($source, 'store_id')) {
                $storeIds = $storeIds->merge(
                    DB::connection('tenant')->table($source)->whereNotNull('store_id')->distinct()->pluck('store_id')
                );
            }
        }

        return $storeIds->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->sort()->values();
    }
}
