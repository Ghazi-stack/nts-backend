<?php

namespace App\Console\Commands;

use App\Services\TenantCredentialResolver;
use Database\Seeders\PaymentMethodsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Removes, from existing tenant databases, the default rows of payment
 * methods that are temporarily excluded from the defaults (config
 * payment_methods.excludedDefaults, e.g. PayPal). Only rows still exactly as
 * PaymentMethodsSeeder created them are deleted; a row a merchant enabled,
 * configured or restricted in any way is kept and reported.
 */
class PruneExcludedPaymentMethods extends Command
{
    protected $signature = 'tenants:prune-excluded-payment-methods
                            {--store-hash= : Process only the specified store}
                            {--dry-run : Report what would be removed without deleting anything}';

    protected $description = 'Remove untouched default rows of payment methods excluded from the defaults (e.g. PayPal)';

    public function handle(TenantCredentialResolver $tenantResolver): int
    {
        $codes = PaymentMethodsSeeder::excludedCodes();
        if ($codes === []) {
            $this->info('No payment methods are excluded from the defaults; nothing to do.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $this->info(($dryRun ? '[dry run] ' : '') . 'Excluded defaults: ' . implode(', ', $codes));

        $query = DB::connection('central')
            ->table('stores')
            ->where('provisioning_status', 'active');

        if ($storeHash = $this->option('store-hash')) {
            $query->where('store_hash', $storeHash);
        }

        $rows = [];
        $failed = 0;

        $query->chunkById(100, function ($stores) use ($tenantResolver, $dryRun, &$rows, &$failed) {
            foreach ($stores as $store) {
                try {
                    $tenantStore = $tenantResolver->connectByStoreHash($store->store_hash);

                    // Store ID = stores.legacy_store_id; stores.id is never used.
                    $tenantStoreId = (int) ($tenantStore->legacy_store_id ?? 0);
                    if ($tenantStoreId <= 0) {
                        throw new \RuntimeException('The store has no store ID (legacy_store_id).');
                    }

                    $result = PaymentMethodsSeeder::pruneExcludedDefaults($tenantStoreId, $dryRun);
                    $rows[] = [$store->store_hash, count($result['removed']), count($result['kept'])];
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("FAILED: {$store->store_hash} - {$e->getMessage()}");
                    report($e);
                } finally {
                    try {
                        $tenantResolver->disconnect();
                    } catch (Throwable $disconnectException) {
                        report($disconnectException);
                    }
                }
            }
        }, 'id');

        $this->table(
            ['Store', $dryRun ? 'Would remove (untouched defaults)' : 'Removed (untouched defaults)', 'Kept (merchant-configured)'],
            $rows
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
