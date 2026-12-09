<?php

namespace App\Console\Commands;

use App\Services\TenantDatabaseManager;
use Database\Seeders\DefaultLocalizationSettingsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Backfill: give every active tenant store the localization categories it
 * is missing (country, physical_dimensions, date_timezone). Existing
 * categories are never changed; safe to run repeatedly.
 */
class EnsureDefaultLocalizationSettings extends Command
{
    protected $signature = 'localization-settings:ensure-defaults
                            {--tenant= : Only this central registry store ID (stores.id)}';

    protected $description = 'Insert missing default localization settings in each active tenant without changing existing settings';

    public function handle(TenantDatabaseManager $tenantDatabaseManager, DefaultLocalizationSettingsSeeder $seeder): int
    {
        $query = DB::connection('central')->table('stores')->orderBy('id');
        if ($this->option('tenant')) {
            $query->where('id', (int) $this->option('tenant'));
        }

        $centralDatabase = DB::connection('central')->getDatabaseName();
        $counts = ['processed' => 0, 'created' => 0, 'existing' => 0, 'skipped' => 0, 'failed' => 0];

        $query->chunkById(100, function ($stores) use ($tenantDatabaseManager, $seeder, $centralDatabase, &$counts) {
            foreach ($stores as $store) {
                $counts['processed']++;
                $label = "store {$store->id}" . (!empty($store->store_hash) ? " ({$store->store_hash})" : '');

                if (($store->provisioning_status ?? null) !== 'active' || empty($store->tenant_database)) {
                    $counts['skipped']++;
                    $this->line("SKIPPED: {$label} - tenant database is not active.");
                    continue;
                }

                $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
                if ($legacyStoreId < 1) {
                    $counts['skipped']++;
                    $this->warn("SKIPPED: {$label} - missing legacy_store_id.");
                    Log::warning('Default localization settings skipped: tenant has no legacy_store_id.', ['registry_store_id' => $store->id]);
                    continue;
                }

                try {
                    $tenantDatabaseManager->connectForStore($store);
                    $database = DB::connection('tenant')->getDatabaseName();
                    if ($database !== $store->tenant_database || $database === $centralDatabase) {
                        throw new RuntimeException("Tenant connection points to the wrong database ({$database}).");
                    }

                    $result = $seeder->run($legacyStoreId);
                    if ($result['status'] === DefaultLocalizationSettingsSeeder::NO_TABLE) {
                        $counts['skipped']++;
                        $this->warn("SKIPPED: {$label} - localization_settings table is missing; run app:migrate-all-tenants first.");
                        continue;
                    }

                    foreach ($result['created'] as $category) {
                        $counts['created']++;
                        $this->info("CREATED: {$label} - default {$category} settings.");
                        Log::info('Default tenant localization category created.', ['registry_store_id' => $store->id, 'legacy_store_id' => $legacyStoreId, 'category' => $category]);
                    }
                    foreach ($result['existing'] as $category) {
                        $counts['existing']++;
                        $this->line("PRESERVED: {$label} - existing {$category} settings unchanged.");
                    }
                } catch (Throwable $e) {
                    $counts['failed']++;
                    $this->error("FAILED: {$label} - {$e->getMessage()}");
                    Log::error('Default localization settings failed for tenant.', [
                        'registry_store_id' => $store->id,
                        'legacy_store_id' => $store->legacy_store_id ?? null,
                        'database' => $store->tenant_database ?? null,
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                    ]);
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
        $this->table(['Result', 'Count'], [
            ['Stores processed', $counts['processed']],
            ['Default categories created', $counts['created']],
            ['Existing categories preserved', $counts['existing']],
            ['Stores skipped', $counts['skipped']],
            ['Stores failed', $counts['failed']],
        ]);

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
