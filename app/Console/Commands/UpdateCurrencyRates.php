<?php

namespace App\Console\Commands;

use App\Models\Currency;
use App\Services\CurrencyRateService;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * BigCommerce-style automatic exchange rates (scheduled every 4 hours).
 *
 * For each active tenant store, refreshes the rate of every display-only
 * currency (is_transactional = false) that has auto_update on, against the
 * store default currency. Transactional currencies keep their static rate.
 */
class UpdateCurrencyRates extends Command
{
    protected $signature = 'currencies:update-rates
                            {--tenant= : Only this central registry store ID}';

    protected $description = 'Refresh automatic (display-only) currency exchange rates for all tenant stores';

    public function handle(TenantCredentialResolver $tenantResolver, CurrencyRateService $rates): int
    {
        $stores = DB::connection('central')
            ->table('stores')
            ->where('provisioning_status', 'active')
            ->whereNotNull('store_hash')
            ->when($this->option('tenant'), fn($q, $id) => $q->where('id', $id))
            ->get(['id', 'store_hash', 'legacy_store_id']);

        if ($stores->isEmpty()) {
            $this->warn('No active tenant stores found.');
            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($stores as $store) {
            try {
                $tenantResolver->connectByStoreHash($store->store_hash);

                // A tenant database may hold currencies for its store id(s);
                // update each store that has a default currency.
                $storeIds = Currency::where('is_default', true)->distinct()->pluck('store_id');

                foreach ($storeIds as $storeId) {
                    $result = $rates->refreshAutoRates((int) $storeId);

                    // No automatic rate could be refreshed at all (e.g. the
                    // rate provider is down): the store keeps stale rates,
                    // which must show up as a failed run, not "Done".
                    if ($result['updated'] === [] && $result['missing'] !== []) {
                        $this->error("Store {$store->id} (tenant store {$storeId}): no live rate for [" . implode(', ', $result['missing']) . ']; rates were not refreshed.');
                        $failed++;
                    }

                    if ($result['updated'] !== [] || $result['missing'] !== []) {
                        $this->info(sprintf(
                            'Store %s (tenant store %s): updated [%s]%s',
                            $store->id,
                            $storeId,
                            implode(', ', $result['updated']),
                            $result['missing'] !== [] ? ' — no live rate for [' . implode(', ', $result['missing']) . ']' : ''
                        ));
                    }
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("Failed store ID {$store->id}: {$e->getMessage()}");
                $failed++;
            } finally {
                $tenantResolver->disconnect();
            }
        }

        $this->info("Done. Failed stores: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
