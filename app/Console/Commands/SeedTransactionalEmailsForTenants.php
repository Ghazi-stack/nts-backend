<?php

namespace App\Console\Commands;

use App\Services\TenantCredentialResolver;
use Database\Seeders\TransactionalEmailTemplateSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Seeds the transactional email templates into every active tenant.
 *
 * ECOMAPI-29: each tenant is opened with its own encrypted credentials
 * through TenantCredentialResolver (previously only the database name was
 * swapped, which needs one database user with access to every tenant).
 * Any failed store makes the command exit with FAILURE.
 */
class SeedTransactionalEmailsForTenants extends Command
{
    protected $signature = 'seed:transactional-emails
                            {--store= : Only this central store registry ID (stores.id)}';

    protected $description = 'Seed transactional emails for all active tenant databases';

    public function handle(TenantCredentialResolver $resolver): int
    {
        $stores = DB::connection('central')
            ->table('stores')
            ->where('provisioning_status', 'active')
            ->whereNotNull('tenant_database')
            ->whereNotNull('store_hash')
            ->when($this->option('store'), fn ($query, $id) => $query->where('id', (int) $id))
            ->orderBy('id')
            ->get(['id', 'store_hash', 'legacy_store_id']);

        if ($stores->isEmpty()) {
            $this->error('No active tenant stores found.');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($stores as $store) {
            if (empty($store->legacy_store_id)) {
                // Never fall back to the registry ID: tenant rows use the legacy ID.
                $this->error("Store {$store->id}: no legacy_store_id; skipped.");
                $failed++;
                continue;
            }

            try {
                $resolver->runForStoreHash($store->store_hash, function () {
                    $seeder = new TransactionalEmailTemplateSeeder();
                    $seeder->setContainer($this->laravel)->setCommand($this);
                    $seeder->__invoke();
                });

                $this->info("Store {$store->id}: templates seeded.");
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error("Store {$store->id}: seeding failed (" . class_basename($e) . ').');
            }
        }

        if ($failed > 0) {
            $this->error("{$failed} store(s) failed.");

            return self::FAILURE;
        }

        $this->info('All tenants processed.');

        return self::SUCCESS;
    }
}
