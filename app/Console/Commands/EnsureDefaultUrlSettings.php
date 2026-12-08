<?php

namespace App\Console\Commands;

use App\Services\TenantDatabaseManager;
use Database\Seeders\DefaultUrlSettingsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class EnsureDefaultUrlSettings extends Command
{
    protected $signature = 'url-settings:ensure-defaults
                            {--tenant= : Only this central registry store ID (stores.id)}';

    protected $description = 'Insert missing default URL settings in each active tenant without changing existing settings';

    public function handle(TenantDatabaseManager $tenantDatabaseManager, DefaultUrlSettingsSeeder $seeder): int
    {
        $query = DB::connection('central')->table('stores')->orderBy('id');
        if ($this->option('tenant')) {
            $query->where('id', (int) $this->option('tenant'));
        }

        $centralDatabase = DB::connection('central')->getDatabaseName();
        $counts = ['processed' => 0, 'inserted' => 0, 'updated' => 0, 'existing' => 0, 'skipped' => 0, 'failed' => 0];

        $query->chunkById(100, function ($stores) use ($tenantDatabaseManager, $seeder, $centralDatabase, &$counts) {
            foreach ($stores as $store) {
                $counts['processed']++;
                $label = "store {$store->id}" . (!empty($store->store_hash) ? " ({$store->store_hash})" : '');

                if (($store->provisioning_status ?? null) !== 'active' || empty($store->tenant_database)) {
                    $counts['skipped']++;
                    $this->line("SKIPPED: {$label} - tenant database is not active.");
                    Log::info('Default URL settings skipped for inactive tenant.', ['registry_store_id' => $store->id]);
                    continue;
                }

                $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
                if ($legacyStoreId < 1) {
                    $counts['skipped']++;
                    $this->warn("SKIPPED: {$label} - missing legacy_store_id.");
                    Log::warning('Default URL settings skipped: tenant has no legacy_store_id.', ['registry_store_id' => $store->id]);
                    continue;
                }

                try {
                    $tenantDatabaseManager->connectForStore($store);
                    $database = DB::connection('tenant')->getDatabaseName();
                    if ($database !== $store->tenant_database || $database === $centralDatabase) {
                        throw new RuntimeException("Tenant connection points to the wrong database ({$database}).");
                    }

                    $result = $seeder->run($legacyStoreId);
                    if ($result['status'] === DefaultUrlSettingsSeeder::NO_TABLE) {
                        $counts['skipped']++;
                        $this->warn("SKIPPED: {$label} - url_settings table is missing; run app:migrate-all-tenants first.");
                        Log::warning('Default URL settings skipped: tenant table is missing.', ['registry_store_id' => $store->id, 'database' => $database]);
                        continue;
                    }

                    foreach ($result['inserted'] as $entity) {
                        $counts['inserted']++;
                        $this->info("INSERTED: {$label} - {$entity} URL setting.");
                        Log::info('Default tenant URL setting inserted.', ['registry_store_id' => $store->id, 'legacy_store_id' => $legacyStoreId, 'entity_type' => $entity]);
                    }
                    foreach ($result['updated'] as $entity) {
                        $counts['updated']++;
                        $this->info("UPDATED: {$label} - missing {$entity} URL defaults initialized.");
                        Log::info('Missing tenant URL defaults initialized.', ['registry_store_id' => $store->id, 'legacy_store_id' => $legacyStoreId, 'entity_type' => $entity]);
                    }
                    foreach ($result['existing'] as $entity) {
                        $counts['existing']++;
                        $this->line("PRESERVED: {$label} - existing {$entity} URL setting unchanged.");
                        Log::info('Existing tenant URL setting preserved.', ['registry_store_id' => $store->id, 'legacy_store_id' => $legacyStoreId, 'entity_type' => $entity]);
                    }
                } catch (Throwable $e) {
                    $counts['failed']++;
                    $this->error("FAILED: {$label} - {$e->getMessage()}");
                    Log::error('Default URL settings failed for tenant.', [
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
            ['URL defaults inserted', $counts['inserted']],
            ['Incomplete URL defaults initialized', $counts['updated']],
            ['Existing entity settings preserved', $counts['existing']],
            ['Stores skipped', $counts['skipped']],
            ['Stores failed', $counts['failed']],
        ]);

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
