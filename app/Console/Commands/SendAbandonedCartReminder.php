<?php

namespace App\Console\Commands;

use App\Services\AbandonedCart\AbandonedCartEmailScheduler;
use App\Services\AbandonedCart\AbandonedCartStoreAlerts;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Abandoned cart saver emails (Marketing > Abandoned cart emails), every
 * five minutes (Console\Kernel). For each active store it connects the
 * tenant and queues the email that is due for each abandoned cart, by the
 * store's own templates ("Send in" delay, coupon, phrases, HTML). See
 * AbandonedCartEmailScheduler for the rules.
 *
 * Replaces the fixed 1hr / 24hr / 48hr emails; the carts.email_*_sent_at
 * columns are no longer written.
 */
class SendAbandonedCartReminder extends Command
{
    protected $signature = 'cart:send-abandoned-reminders';

    protected $description = 'Queue due abandoned cart saver emails across all active tenants';

    public function handle(TenantCredentialResolver $tenantResolver, AbandonedCartEmailScheduler $scheduler, AbandonedCartStoreAlerts $storeAlerts): int
    {
        $queued = 0;
        $skipped = 0;
        $failedStores = 0;

        $stores = DB::connection('central')
            ->table('stores')
            ->where('provisioning_status', 'active')
            ->whereNotNull('store_hash')
            ->pluck('store_hash');

        $this->info("Found {$stores->count()} active stores.");

        foreach ($stores as $storeHash) {
            try {
                $store = $tenantResolver->connectByStoreHash($storeHash);

                // Tenant tables use the legacy store ID when the store has one.
                $tenantStoreId = (int) ($store->legacy_store_id ?? $store->id);

                $result = $scheduler->queueDueEmails($storeHash, $tenantStoreId);
                $queued += $result['queued'];
                $skipped += $result['skipped'];

                $this->line("Store {$storeHash}: queued {$result['queued']}, skipped {$result['skipped']}.");

                // Store alerts (Settings > Miscellaneous): abandoned and
                // converted cart emails to the merchant. Never stops the run.
                try {
                    $alerts = $storeAlerts->run($tenantStoreId);
                    if ($alerts['recorded'] || $alerts['abandonedAlerts'] || $alerts['converted']) {
                        $this->line("Store {$storeHash}: abandoned carts recorded {$alerts['recorded']}, store alerts {$alerts['abandonedAlerts']}, converted {$alerts['converted']}.");
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            } catch (Throwable $e) {
                $failedStores++;
                report($e);
                $this->error("Store {$storeHash} failed: {$e->getMessage()}");
            } finally {
                $tenantResolver->disconnect();
            }
        }

        $this->newLine();
        $this->info("Emails queued: {$queued}");
        $this->info("Shoppers skipped: {$skipped}");
        $this->info("Stores failed: {$failedStores}");

        return $failedStores > 0 ? self::FAILURE : self::SUCCESS;
    }
}
