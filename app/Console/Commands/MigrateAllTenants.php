<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\TenantDatabaseManager;
use App\Services\TenantMigrationRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MigrateAllTenants extends Command
{
    protected $signature = 'app:migrate-all-tenants
                            {--tenant= : Migrate only one central registry store ID}';

    protected $description = 'Run pending tenant migrations across all tenant databases';

    public function handle(
        TenantDatabaseManager $tenantDatabaseManager,
        TenantMigrationRunner $migrationRunner
    ): int
    {
        $migrationPath = database_path('migrations/tenant');

        if (!is_dir($migrationPath)) {
            $this->error("Tenant migrations directory not found: {$migrationPath}");

            return self::FAILURE;
        }

        /*
         * Fetch registry records explicitly from the central database.
         * Adjust the model/query if your registry uses another model.
         */
        $storesQuery = DB::connection('central')
        ->table('stores')
        ->where('provisioning_status', 'active');

        if ($this->option('tenant')) {
            $storesQuery->where('id', $this->option('tenant'));
        }

        $stores = $storesQuery->get();

        if ($stores->isEmpty()) {
            $this->warn('No tenant registry records found.');

            return self::SUCCESS;
        }

        $succeeded = 0;
        $failed = 0;

        foreach ($stores as $store) {
            $this->newLine();
            $this->info("Migrating store ID {$store->id}: {$store->name}");

            try {
                /*
                 * Reuse the application's existing tenant connection logic.
                 * This method must configure the "tenant" connection for
                 * the supplied central registry store.
                 */
                $tenantDatabaseManager->connectForStore($store);

                // Verify that a tenant database is actually selected.
                $connection = DB::connection('tenant');
                $databaseName = $connection->getDatabaseName();

                if (!$databaseName) {
                    throw new \RuntimeException(
                        'Tenant connection has no selected database.'
                    );
                }

                $this->line("Database: {$databaseName}");

                /*
                 * Run pending migrations for this tenant only.
                 * Each tenant maintains its own tenant_migrations table.
                 */
                $exitCode = $migrationRunner->migrateCurrentTenant();

                if ($exitCode !== self::SUCCESS) {
                    throw new \RuntimeException(
                        "Migration command exited with code {$exitCode}."
                    );
                }

                $succeeded++;

                $this->info("SUCCESS: Store ID {$store->id}");

                $this->ensureDefaultCurrency($store);
                $this->ensureDefaultUrlSettings($store);
                $this->ensureDefaultLocalizationSettings($store);
                $this->ensureDefaultMiscellaneousSettings($store);
                $this->pruneExcludedPaymentMethods($store);

                Log::info('Tenant migrations completed', [
                    'store_id' => $store->id,
                    'database' => $databaseName,
                ]);
            } catch (Throwable $e) {
                $failed++;

                $this->error(
                    "FAILED: Store ID {$store->id}: {$e->getMessage()}"
                );

                Log::error('Tenant migration failed', [
                    'store_id' => $store->id,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            } finally {
                /*
                 * Disconnect before switching to the next tenant.
                 * Keep the central connection available for the registry.
                 */
                try {
                    $tenantDatabaseManager->disconnect();
                } catch (Throwable $disconnectError) {
                    Log::warning('Tenant disconnect failed after migration', [
                        'store_id' => $store->id,
                        'message' => $disconnectError->getMessage(),
                    ]);
                }
            }
        }

        $this->newLine();
        $this->info("Migration run finished. Successful: {$succeeded}; Failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Deployment coverage for stores created before default currencies were
     * seeded: a store with no currency gets USD (currencies:ensure-default-usd
     * rules). One existence check per store; existing currencies are never
     * changed. Not fatal: a failure is reported and the migration result
     * stands (rerun `php artisan currencies:ensure-default-usd --tenant=<id>`).
     */
    private function ensureDefaultCurrency(object $store): void
    {
        $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
        if ($legacyStoreId < 1) {
            return;
        }

        try {
            $result = app(\Database\Seeders\DefaultCurrencySeeder::class)->run($legacyStoreId);

            if ($result === \Database\Seeders\DefaultCurrencySeeder::CREATED) {
                $this->info("Default USD currency created for store ID {$store->id}.");
            }
        } catch (Throwable $e) {
            report($e);
            $this->warn("Default currency check failed for store ID {$store->id}: {$e->getMessage()}");
        }
    }

    /** Add only missing URL defaults; customized entity records are preserved. */
    private function ensureDefaultUrlSettings(object $store): void
    {
        $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
        if ($legacyStoreId < 1) {
            return;
        }

        try {
            $result = app(\Database\Seeders\DefaultUrlSettingsSeeder::class)->run($legacyStoreId);

            foreach ($result['inserted'] as $entity) {
                $this->info("Default {$entity} URL setting created for store ID {$store->id}.");
            }
            foreach ($result['updated'] as $entity) {
                $this->info("Missing {$entity} URL defaults initialized for store ID {$store->id}.");
            }
            foreach ($result['existing'] as $entity) {
                $this->line("Existing {$entity} URL setting preserved for store ID {$store->id}.");
            }
            if ($result['status'] === \Database\Seeders\DefaultUrlSettingsSeeder::NO_TABLE) {
                $this->warn("URL settings table missing for store ID {$store->id}; run tenant migrations first.");
            }
        } catch (Throwable $e) {
            report($e);
            $this->warn("Default URL settings check failed for store ID {$store->id}: {$e->getMessage()}");
        }
    }

    /** Add only missing localization categories; existing settings are preserved. */
    private function ensureDefaultLocalizationSettings(object $store): void
    {
        $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
        if ($legacyStoreId < 1) {
            return;
        }

        try {
            $result = app(\Database\Seeders\DefaultLocalizationSettingsSeeder::class)->run($legacyStoreId);
            if ($result['status'] === \Database\Seeders\DefaultLocalizationSettingsSeeder::NO_TABLE) {
                $this->warn("Localization settings table missing for store ID {$store->id}; run tenant migrations first.");
            } elseif ($result['created'] !== []) {
                $this->info('Default localization settings (' . implode(', ', $result['created']) . ") created for store ID {$store->id}.");
            }
        } catch (Throwable $e) {
            report($e);
            $this->warn("Localization settings check failed for store ID {$store->id}: {$e->getMessage()}");
        }
    }

    /**
     * Removes the untouched default rows of payment methods excluded from the
     * defaults (config payment_methods.excludedDefaults, e.g. PayPal), with
     * the same rules as tenants:prune-excluded-payment-methods: a row a
     * merchant enabled, configured or restricted is kept and reported.
     * Repeatable; not fatal (rerun
     * `php artisan tenants:prune-excluded-payment-methods --store-hash=<hash>`).
     */
    private function pruneExcludedPaymentMethods(object $store): void
    {
        $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
        if ($legacyStoreId < 1 || \Database\Seeders\PaymentMethodsSeeder::excludedCodes() === []) {
            return;
        }

        try {
            if (!\Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('store_payment_methods')) {
                return;
            }

            $result = \Database\Seeders\PaymentMethodsSeeder::pruneExcludedDefaults($legacyStoreId);
            $removed = count($result['removed']);
            $kept = count($result['kept']);

            if ($removed > 0) {
                $this->info("Excluded default payment methods removed for store ID {$store->id}: {$removed}.");
            }
            if ($kept > 0) {
                $this->warn("Merchant-configured excluded payment methods kept for store ID {$store->id}: {$kept}.");
            }
            if ($removed > 0 || $kept > 0) {
                Log::info('Excluded default payment methods pruned', [
                    'store_id' => $store->id,
                    'removed' => $result['removed'],
                    'kept' => $result['kept'],
                ]);
            }
        } catch (Throwable $e) {
            report($e);
            $this->warn("Excluded payment method cleanup failed for store ID {$store->id}: {$e->getMessage()}");
        }
    }

    /** Add only absent miscellaneous defaults; preserve all tenant values. */
    private function ensureDefaultMiscellaneousSettings(object $store): void
    {
        $legacyStoreId = (int) ($store->legacy_store_id ?? 0);
        if ($legacyStoreId < 1) {
            return;
        }

        try {
            $result = app(\Database\Seeders\DefaultMiscellaneousSettingsSeeder::class)->run($legacyStoreId);
            if ($result === \Database\Seeders\DefaultMiscellaneousSettingsSeeder::NO_TABLE) {
                $this->warn("Store settings table missing for store ID {$store->id}; run tenant migrations first.");
            } elseif ($result === \Database\Seeders\DefaultMiscellaneousSettingsSeeder::CREATED) {
                $this->info("Default miscellaneous settings created for store ID {$store->id}.");
            } elseif ($result === \Database\Seeders\DefaultMiscellaneousSettingsSeeder::UPDATED) {
                $this->info("Missing miscellaneous defaults added for store ID {$store->id}.");
            }
        } catch (Throwable $e) {
            report($e);
            $this->warn("Miscellaneous settings check failed for store ID {$store->id}: {$e->getMessage()}");
        }
    }
}
