<?php

namespace App\Console\Commands;

use App\Services\TenantDatabaseManager;
use Database\Seeders\DefaultCurrencySeeder;
use Database\Seeders\DefaultMiscellaneousSettingsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Gives every existing store that has no currency the default USD currency
 * (see DefaultCurrencySeeder). Stores that already have any currency are
 * never changed. Safe to run repeatedly.
 *
 * Each store is handled in its own tenant database, with its own store ID
 * (stores.legacy_store_id). Stores that are not active or not provisioned
 * are skipped; a failing store is reported and the others continue.
 */
class EnsureDefaultUsdCurrency extends Command
{
    protected $signature = 'currencies:ensure-default-usd
                            {--tenant= : Only this central registry store ID (stores.id)}';

    protected $description = 'Create the default USD currency for stores whose tenant currencies table has none (existing currencies are never changed)';

    public function handle(
        TenantDatabaseManager $tenantDatabaseManager,
        DefaultCurrencySeeder $seeder,
        DefaultMiscellaneousSettingsSeeder $miscellaneousSeeder
    ): int
    {
        $query = DB::connection('central')->table('stores')->orderBy('id');
        if ($this->option('tenant')) {
            $query->where('id', (int) $this->option('tenant'));
        }

        $centralDatabase = DB::connection('central')->getDatabaseName();
        $counts = ['processed' => 0, 'created' => 0, 'existing' => 0, 'skipped' => 0, 'failed' => 0];

        $query->chunkById(100, function ($stores) use ($tenantDatabaseManager, $seeder, $miscellaneousSeeder, $centralDatabase, &$counts) {
            foreach ($stores as $store) {
                $counts['processed']++;
                $label = "store {$store->id}" . (!empty($store->store_hash) ? " ({$store->store_hash})" : '');

                // Not provisioned, provisioning, failed or inactive: no usable tenant database.
                if (($store->provisioning_status ?? null) !== 'active' || empty($store->tenant_database)) {
                    $counts['skipped']++;
                    $this->line("SKIPPED: {$label} - tenant database not active (status: " . ($store->provisioning_status ?? 'none') . ').');
                    continue;
                }

                $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
                if ($legacyStoreId < 1) {
                    $counts['skipped']++;
                    $this->warn("SKIPPED: {$label} - no store ID (legacy_store_id).");
                    continue;
                }

                try {
                    $tenantDatabaseManager->connectForStore($store);

                    // Never write to central: the tenant connection must point to this store's database.
                    $database = DB::connection('tenant')->getDatabaseName();
                    if ($database !== $store->tenant_database || $database === $centralDatabase) {
                        throw new RuntimeException("Tenant connection points to the wrong database ({$database}).");
                    }

                    $result = $seeder->run($legacyStoreId);
                    $miscellaneousResult = $miscellaneousSeeder->run($legacyStoreId);
                    // A store without the currencies table is not migrated yet: skipped below, not failed.
                    if ($result !== DefaultCurrencySeeder::NO_TABLE && $miscellaneousResult === DefaultMiscellaneousSettingsSeeder::NO_TABLE) {
                        throw new RuntimeException('Tenant store_settings table is missing (run app:migrate-all-tenants first).');
                    }

                    if ($result === DefaultCurrencySeeder::CREATED) {
                        $counts['created']++;
                        $this->info("CREATED: {$label} - USD added for store ID {$legacyStoreId}.");
                    } elseif ($result === DefaultCurrencySeeder::EXISTS) {
                        $counts['existing']++;
                        $this->line("EXISTS: {$label} - currencies already configured; unchanged.");
                    } else {
                        $counts['skipped']++;
                        $this->warn("SKIPPED: {$label} - no currencies table (run app:migrate-all-tenants first).");
                    }
                } catch (Throwable $e) {
                    $counts['failed']++;
                    $this->error("FAILED: {$label} - {$e->getMessage()}");
                    report($e);
                } finally {
                    try {
                        $tenantDatabaseManager->disconnect();
                    } catch (Throwable $disconnectError) {
                        report($disconnectError);
                    }
                }
            }
        }, 'id');

        $this->newLine();
        $this->table(['Result', 'Stores'], [
            ['Processed', $counts['processed']],
            ['USD created', $counts['created']],
            ['Already had currencies (unchanged)', $counts['existing']],
            ['Skipped (inactive, unprovisioned or no table)', $counts['skipped']],
            ['Failed', $counts['failed']],
        ]);

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
