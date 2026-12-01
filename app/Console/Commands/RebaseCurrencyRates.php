<?php

namespace App\Console\Commands;

use App\Models\Currency;
use App\Services\CurrencyRateService;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One-time fix for legacy currency data.
 *
 * Rates must mean "1 store default currency = X of this currency", with the
 * default currency at 1. Older data was saved against another base (e.g.
 * default GBP stored as 0.758, i.e. USD-based). This divides every rate of a
 * store by its default currency's rate. Safe to run again: stores whose
 * default is already 1 are skipped.
 */
class RebaseCurrencyRates extends Command
{
    protected $signature = 'currencies:rebase-to-default
                            {--tenant= : Only this central registry store ID}
                            {--dry-run : Show the new rates without saving}';

    protected $description = 'Re-express all currency rates relative to each store default currency (default = 1)';

    public function handle(TenantCredentialResolver $tenantResolver, CurrencyRateService $rates): int
    {
        $dryRun = (bool) $this->option('dry-run');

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

                $defaults = Currency::where('is_default', true)->get();

                foreach ($defaults as $default) {
                    $divisor = (float) $default->exchange_rate;

                    if ($divisor > 0 && abs($divisor - 1.0) < 0.0000005) {
                        $this->line("Store {$store->id} / {$default->store_id}: already based on {$default->code}, skipped.");
                        continue;
                    }

                    $this->info("Store {$store->id} / {$default->store_id}: default {$default->code} rate {$divisor} → 1");

                    if ($divisor > 0) {
                        $rows = Currency::where('store_id', $default->store_id)->orderBy('code')->get()
                            ->map(fn($c) => [
                                $c->code,
                                $c->exchange_rate,
                                $c->is($default) ? '1.000000' : number_format(((float) $c->exchange_rate) / $divisor, 6, '.', ''),
                            ]);
                        $this->table(['Code', 'Old rate', 'New rate'], $rows->all());
                    }

                    if (!$dryRun) {
                        $rates->rebaseToDefault((int) $default->store_id);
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

        $this->info($dryRun ? 'Dry run: nothing saved.' : "Done. Failed stores: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
