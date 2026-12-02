<?php

namespace App\Console\Commands;

use App\Services\TenantCredentialResolver;
use Database\Seeders\ShippingSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SeedTenantShipping extends Command
{
    protected $signature = 'tenants:seed-shipping
                            {--store-hash= : Seed only the specified store}';

    protected $description = 'Seed the default shipping zones and methods in existing tenant databases (stores that already have them are skipped)';

    public function handle(
        TenantCredentialResolver $tenantResolver,
        ShippingSeeder $shippingSeeder
    ): int {
        $this->info('Starting tenant shipping seeding...');

        if (blank(config('services.fedex.client_id'))) {
            $this->warn('FEDEX_* credentials are not set: FedEx methods will be created disabled and unconnected.');
        }

        $query = DB::connection('central')
            ->table('stores')
            ->where('provisioning_status', 'active');

        // Optional: process only one store.
        $storeHash = $this->option('store-hash');

        if ($storeHash) {
            $query->where('store_hash', $storeHash);
        }

        $processed = 0;
        $seeded = 0;
        $skipped = 0;
        $failed = 0;

        $query->chunkById(100, function ($stores) use (
            $tenantResolver,
            $shippingSeeder,
            &$processed,
            &$seeded,
            &$skipped,
            &$failed
        ) {
            foreach ($stores as $store) {
                $processed++;

                $this->newLine();
                $this->line("Processing store: {$store->store_hash}");

                try {
                    // Connect to this store's tenant database.
                    $tenantStore = $tenantResolver->connectByStoreHash(
                        $store->store_hash
                    );

                    // Store ID = stores.legacy_store_id; stores.id is never used.
                    $tenantStoreId = (int) ($tenantStore->legacy_store_id ?? 0);

                    if ($tenantStoreId <= 0) {
                        throw new \RuntimeException(
                            'The store has no store ID (legacy_store_id).'
                        );
                    }

                    $result = $shippingSeeder->run($tenantStoreId);

                    if ($result['zones']) {
                        $seeded++;
                    } else {
                        $skipped++;
                    }

                    $this->info(sprintf(
                        'SUCCESS: %s - zones %s.',
                        $store->store_hash,
                        $result['zones'] ? 'created' : 'skipped (exists)'
                    ));

                    if ($result['orphan_zones'] > 0) {
                        $this->warn(
                            "WARNING: {$store->store_hash} has {$result['orphan_zones']} "
                            . 'shipping zone(s) without store_id. They are not used by '
                            . 'the dashboard or checkout and were left unchanged.'
                        );
                    }
                } catch (Throwable $e) {
                    $failed++;

                    $this->error(
                        "FAILED: {$store->store_hash} - {$e->getMessage()}"
                    );

                    report($e);
                } finally {
                    // Always disconnect before processing another tenant.
                    try {
                        $tenantResolver->disconnect();
                    } catch (Throwable $disconnectException) {
                        report($disconnectException);

                        $this->error(
                            "WARNING: Could not cleanly disconnect tenant "
                            . "{$store->store_hash}."
                        );
                    }
                }
            }
        }, 'id');

        $this->newLine();
        $this->info('Shipping seeding completed.');
        $this->table(
            ['Result', 'Count'],
            [
                ['Total stores processed', $processed],
                ['Seeded', $seeded],
                ['Skipped (already configured)', $skipped],
                ['Failed', $failed],
            ]
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
