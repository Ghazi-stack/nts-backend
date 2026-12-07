<?php

namespace App\Console\Commands;

use App\Models\StoreStripeCurrencyConnection;
use App\Services\StripeAccountStatusService;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records Stripe capability data for currency connections, e.g. connections
 * made before capability tracking existed. Without it those connections are
 * reported as account_unverified and are not used for payments.
 *
 * Read-only against Stripe (account + country spec). Dry run by default.
 */
class RefreshStripeAccountStatus extends Command
{
    protected $signature = 'stripe:refresh-account-status
                            {--store-hash= : Only this store (store_hash)}
                            {--only-missing : Only connections with no recorded status}
                            {--apply : Save the refreshed status (default is a dry run)}';

    protected $description = 'Refresh connected Stripe account capabilities for currency connections';

    public function handle(TenantCredentialResolver $tenantResolver, StripeAccountStatusService $statusService): int
    {
        $apply = (bool) $this->option('apply');
        $stores = DB::connection('central')->table('stores')
            ->where('provisioning_status', 'active')
            ->when($this->option('store-hash'), fn ($query, $hash) => $query->where('store_hash', $hash))
            ->orderBy('id')
            ->get();

        $this->info($apply ? 'Applying refreshed account status.' : 'Dry run: nothing will be saved (use --apply).');
        $refreshed = 0;
        $failed = 0;

        foreach ($stores as $store) {
            try {
                $tenantResolver->connectByStoreHash($store->store_hash);
                // Store ID = stores.legacy_store_id; stores.id is never a store ID.
                $tenantStoreId = app(\App\Services\StoreIdentity::class)->storeId($store);
                if ($tenantStoreId === null) {
                    throw new \RuntimeException('The store has no store ID (legacy_store_id).');
                }

                $connections = StoreStripeCurrencyConnection::forStore($tenantStoreId)
                    ->where('is_connected', true)
                    ->whereNotNull('stripe_account_id')
                    ->when($this->option('only-missing'), fn ($query) => $query->whereNull('account_status'))
                    ->get();

                foreach ($connections as $connection) {
                    $environment = $connection->livemode ? 'live' : 'sandbox';
                    try {
                        // Wallet eligibility is read too, so a refresh never
                        // drops the account_status.wallets snapshot.
                        $status = $statusService->fetch($connection->stripe_account_id, $environment, [
                            'storeId' => $tenantStoreId,
                            'currency' => (string) $connection->currency,
                        ]);
                        // A domain or configuration Stripe could not read
                        // this time keeps its last verified result.
                        $previousWallets = $connection->account_status['wallets'] ?? null;
                        if (is_array($previousWallets)) {
                            $fresh = $status['wallets'] ?? [];
                            if (!empty($fresh['domainError'])) {
                                $fresh = array_replace($fresh, array_intersect_key($previousWallets, array_flip(\App\Services\StripeWalletEligibilityService::DOMAIN_FIELDS)));
                            }
                            if (!empty($fresh['paymentMethodConfiguration']['error'])
                                && ($previousWallets['paymentMethodConfiguration']['id'] ?? null) === $fresh['paymentMethodConfiguration']['id']
                                && empty($previousWallets['paymentMethodConfiguration']['error'])) {
                                $fresh['paymentMethodConfiguration'] = $previousWallets['paymentMethodConfiguration'];
                            }
                            $status['wallets'] = $fresh;
                        }
                        $evaluation = $statusService->evaluate($status, $connection->currency);
                        $this->line(sprintf(
                            'Store %s %s %s (%s): %s',
                            $store->store_hash,
                            $connection->currency,
                            $connection->stripe_account_id,
                            $environment,
                            $evaluation['available'] ? 'available' : 'unavailable: ' . $evaluation['reason']
                        ));

                        if ($apply) {
                            $connection->account_status = $status;
                            $connection->save();
                            // Activates a currency waiting for this account.
                            $activation = app(\App\Services\StripeCurrencyConnectionService::class)
                                ->syncActivation($tenantStoreId, (string) $connection->currency, $status, false);
                            if ($activation === 'activated') {
                                $this->line("  {$connection->currency}: Stripe activated.");
                            }
                        }
                        $refreshed++;
                    } catch (Throwable $e) {
                        $failed++;
                        $this->error(sprintf(
                            'Store %s %s %s: %s',
                            $store->store_hash,
                            $connection->currency,
                            $connection->stripe_account_id,
                            get_class($e)
                        ));
                        Log::warning('Stripe account status refresh failed', [
                            'store_hash' => $store->store_hash,
                            'currency' => $connection->currency,
                            'stripe_account_id' => $connection->stripe_account_id,
                            'exception_type' => get_class($e),
                        ]);
                    }
                }
            } catch (Throwable $e) {
                $failed++;
                $this->error("Store {$store->store_hash}: " . get_class($e));
            } finally {
                try {
                    $tenantResolver->disconnect();
                } catch (Throwable) {
                }
            }
        }

        $this->info("Refreshed: {$refreshed}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
