<?php

namespace App\Console\Commands;

use App\Services\ProductReviewRequestService;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Settings > Miscellaneous > Product Review Emails: emails customers the
 * store's "Product Review Request" template N days after their order was
 * marked Shipped or Completed. Scheduled hourly (App\Console\Kernel).
 */
class SendProductReviewRequests extends Command
{
    protected $signature = 'reviews:send-review-requests {--store= : Only this store hash (store-xxxxxxxxxxxx)}';

    protected $description = 'Send product review request emails that are due, across all active stores';

    public function handle(TenantCredentialResolver $tenantResolver, ProductReviewRequestService $service): int
    {
        $query = DB::connection('central')
            ->table('stores')
            ->where('provisioning_status', 'active')
            ->whereNotNull('store_hash');

        if ($this->option('store')) {
            $query->where('store_hash', $this->option('store'));
        }

        $storeHashes = $query->pluck('store_hash');
        $totals = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        $failedStores = 0;

        foreach ($storeHashes as $storeHash) {
            try {
                $store = $tenantResolver->connectByStoreHash($storeHash);
                $tenantStoreId = (int) ($store->legacy_store_id ?? $store->id);

                $result = $service->sendDueForStore($tenantStoreId);

                if (!$result['enabled']) {
                    continue;
                }

                foreach ($totals as $key => $value) {
                    $totals[$key] = $value + $result[$key];
                }

                if ($result['sent'] || $result['failed']) {
                    $this->info("{$storeHash}: sent {$result['sent']}, failed {$result['failed']}");
                }
            } catch (Throwable $e) {
                $failedStores++;
                report($e);
                $this->warn("{$storeHash}: {$e->getMessage()}");
            }
        }

        $this->info("Review requests sent: {$totals['sent']}, failed: {$totals['failed']}, stores with errors: {$failedStores}.");

        return self::SUCCESS;
    }
}
