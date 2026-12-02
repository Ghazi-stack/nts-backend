<?php

namespace App\Console\Commands;

use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Finds payment/Stripe rows in a tenant database whose store_id is not the
 * store ID (stores.legacy_store_id). Stores without one are skipped.
 *
 * Only rows carrying the store's own central stores.id are re-keyed, and only
 * when no row already exists under the tenant store ID for the same unique
 * key. Every other mismatch is reported for manual review. Dry run by
 * default; nothing is deleted.
 */
class RepairStripeStoreIds extends Command
{
    protected $signature = 'stripe:repair-store-ids
                            {--store-hash= : Only this store (store_hash)}
                            {--apply : Re-key repairable rows (default is a dry run)}';

    protected $description = 'Report and repair payment/Stripe tenant rows saved with the central store ID instead of the tenant store ID';

    /** Tenant table => columns that, with store_id, form its unique key. */
    private const TABLES = [
        'store_payment_methods' => ['method_code'],
        'store_payment_method_providers' => ['method_code', 'provider_code'],
        'store_stripe_currency_connections' => ['currency'],
        'store_stripe_webhook_endpoints' => ['environment'],
        'stripe_webhook_events' => ['event_id'],
    ];

    public function handle(TenantCredentialResolver $tenantResolver): int
    {
        $apply = (bool) $this->option('apply');
        $stores = DB::connection('central')->table('stores')
            ->where('provisioning_status', 'active')
            ->whereNotNull('store_hash')
            ->when($this->option('store-hash'), fn ($query, $hash) => $query->where('store_hash', $hash))
            ->orderBy('id')
            ->get();

        $this->info($apply ? 'Applying repairs.' : 'Dry run: nothing will be written (use --apply).');
        $failures = 0;
        $pending = 0;

        foreach ($stores as $store) {
            try {
                $tenantResolver->connectByStoreHash($store->store_hash);
                // The store ID is stores.legacy_store_id. The registry primary
                // key is read only as the wrong value this command looks for.
                $tenantStoreId = app(\App\Services\StoreIdentity::class)->storeId($store);
                if ($tenantStoreId === null) {
                    $this->warn("Store {$store->store_hash}: no store ID (legacy_store_id); skipped.");
                    continue;
                }
                $registryPrimaryKey = (int) $store->id;

                foreach (self::TABLES as $table => $keyColumns) {
                    if (!Schema::connection('tenant')->hasTable($table)) {
                        continue;
                    }

                    $foreignIds = DB::connection('tenant')->table($table)
                        ->where('store_id', '!=', $tenantStoreId)
                        ->select('store_id', DB::raw('COUNT(*) as row_count'))
                        ->groupBy('store_id')
                        ->get();

                    foreach ($foreignIds as $foreign) {
                        $foreignId = (int) $foreign->store_id;
                        $repairable = $foreignId === $registryPrimaryKey && $registryPrimaryKey !== $tenantStoreId;
                        $result = $repairable
                            ? $this->rekey($table, $keyColumns, $foreignId, $tenantStoreId, $apply)
                            : ['rekeyed' => 0, 'conflicts' => (int) $foreign->row_count];

                        if (!$apply && $repairable) {
                            $pending += $result['rekeyed'];
                        }

                        $this->line(json_encode([
                            'storeHash' => $store->store_hash,
                            'storeId' => $tenantStoreId,
                            'table' => $table,
                            'foundStoreId' => $foreignId,
                            'rows' => (int) $foreign->row_count,
                            'classification' => $repairable ? 'central_store_id_used' : 'unknown_store_id',
                            ($apply ? 'rekeyed' : 'wouldRekey') => $result['rekeyed'],
                            'manualReview' => $result['conflicts'],
                        ], JSON_UNESCAPED_SLASHES));
                    }
                }

                $this->reportCentralMappings($tenantStoreId, $store->store_hash);
            } catch (Throwable $e) {
                $failures++;
                $this->error("Store {$store->store_hash}: " . get_class($e));
                Log::warning('Stripe store ID repair failed', [
                    'store_hash' => $store->store_hash,
                    'exception_type' => get_class($e),
                ]);
            } finally {
                try {
                    $tenantResolver->disconnect();
                } catch (Throwable) {
                }
            }
        }

        if (!$apply) {
            $this->comment("Dry run only. Rows that --apply would re-key: {$pending}.");
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Move rows from the central store ID to the tenant store ID unless a row
     * with the same unique key already exists there (left for manual review).
     *
     * @return array{rekeyed: int, conflicts: int}
     */
    private function rekey(string $table, array $keyColumns, int $fromId, int $toId, bool $apply): array
    {
        $tenant = DB::connection('tenant');

        $work = function () use ($tenant, $table, $keyColumns, $fromId, $toId, $apply) {
            $rekeyed = 0;
            $conflicts = 0;
            $rows = $tenant->table($table)->where('store_id', $fromId)
                ->when($apply, fn ($query) => $query->lockForUpdate())
                ->get(array_merge(['id'], $keyColumns));

            foreach ($rows as $row) {
                $conflict = $tenant->table($table)->where('store_id', $toId);
                foreach ($keyColumns as $column) {
                    $conflict->where($column, $row->{$column});
                }

                if ($conflict->exists()) {
                    $conflicts++;
                    continue;
                }

                if ($apply) {
                    $tenant->table($table)->where('id', $row->id)->where('store_id', $fromId)
                        ->update(['store_id' => $toId]);
                }
                $rekeyed++;
            }

            return ['rekeyed' => $rekeyed, 'conflicts' => $conflicts];
        };

        return $apply ? $tenant->transaction($work) : $work();
    }

    /**
     * Central stripe_currency_accounts are keyed by the store ID
     * (legacy_store_id). Report active mappings with no matching tenant
     * connection for this store (read only).
     */
    private function reportCentralMappings(int $tenantStoreId, string $storeHash): void
    {
        if (!Schema::connection('central')->hasTable('stripe_currency_accounts')
            || !Schema::connection('tenant')->hasTable('store_stripe_currency_connections')) {
            return;
        }

        $mappings = DB::connection('central')->table('stripe_currency_accounts')
            ->where('store_id', $tenantStoreId)
            ->where('is_active', true)
            ->get(['currency', 'stripe_account_id']);

        foreach ($mappings as $mapping) {
            $matched = DB::connection('tenant')->table('store_stripe_currency_connections')
                ->where('store_id', $tenantStoreId)
                ->where('currency', strtoupper((string) $mapping->currency))
                ->where('stripe_account_id', $mapping->stripe_account_id)
                ->exists();

            if (!$matched) {
                $this->line(json_encode([
                    'storeHash' => $storeHash,
                    'storeId' => $tenantStoreId,
                    'table' => 'stripe_currency_accounts',
                    'currency' => strtoupper((string) $mapping->currency),
                    'classification' => 'active_central_mapping_without_tenant_connection',
                    'manualReview' => 1,
                ], JSON_UNESCAPED_SLASHES));
            }
        }
    }
}
