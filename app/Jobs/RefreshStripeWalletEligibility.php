<?php

namespace App\Jobs;

use App\Services\StripeWalletEligibilityRefresher;
use App\Services\TenantCredentialResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Re-checks the eligibility of every Stripe payment option of one currency
 * connection - account capabilities (card, Link), payment method domain
 * (Apple Pay, Google Pay, Link) and Payment Method Configuration
 * (StripeWalletEligibilityRefresher::refresh). Dispatched with
 * afterResponse(): it runs in the same process once the response has been
 * sent, so it needs no queue worker and the shopper never waits for Stripe.
 *
 * By then ConnectTenantDatabase has already released the request's tenant
 * connection (host, database and login cleared), and a Connect webhook or
 * a nested call may have left another store's tenant connected. So the job
 * runs in its own store's tenant database: the connection already open
 * when it is that store's database, otherwise the store's own registry
 * credentials (TenantCredentialResolver::runForStoreId, by
 * stores.legacy_store_id), restoring the previous state afterwards.
 */
class RefreshStripeWalletEligibility
{
    use Dispatchable, Queueable;

    public function __construct(
        public int $storeId,
        public string $currency,
        public string $stripeAccountId,
        public string $environment,
        public bool $onlyIfStale = true
    ) {}

    /** Set once handled: terminating callbacks of a long-lived app can run again. */
    private bool $handled = false;

    public function handle(StripeWalletEligibilityRefresher $refresher): void
    {
        if ($this->handled) {
            return;
        }
        $this->handled = true;

        $refresh = fn () => $refresher->refresh($this->storeId, $this->currency, $this->stripeAccountId, $this->environment, $this->onlyIfStale);

        if ($this->tenantIsConnectedToStore()) {
            // Never throws: the refresher logs and keeps the last snapshot.
            $refresh();

            return;
        }

        try {
            app(TenantCredentialResolver::class)->runForStoreId($this->storeId, $refresh);
        } catch (Throwable $exception) {
            // The store's tenant could not be opened (store inactive, registry
            // credentials missing or rejected). Nothing was recorded; the
            // next settings read or merchant trigger schedules the check again.
            Log::warning('Stripe payment eligibility could not be refreshed: the store\'s tenant database could not be opened.', [
                'store_id' => $this->storeId,
                'currency' => strtoupper($this->currency),
                'stripe_account_id' => $this->stripeAccountId,
                'environment' => $this->environment,
                'exception_type' => get_class($exception),
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Whether the tenant connection is configured for this store's own
     * database (stores.tenant_database of the active store with this
     * legacy_store_id). A registry without per-store databases (no
     * tenant_database recorded) keeps the configured connection.
     */
    private function tenantIsConnectedToStore(): bool
    {
        $current = config('database.connections.tenant.database');
        if (!is_string($current) || $current === '') {
            return false;
        }
        // A released server connection has neither host nor database (a
        // file-based SQLite connection has no host).
        if (config('database.connections.tenant.driver') !== 'sqlite'
            && empty(config('database.connections.tenant.host'))) {
            return false;
        }

        try {
            $expected = DB::connection('central')->table('stores')
                ->where('legacy_store_id', $this->storeId)
                ->value('tenant_database');
        } catch (Throwable) {
            // Registry without a tenant_database column: single database.
            return true;
        }

        return !is_string($expected) || $expected === '' || hash_equals($expected, $current);
    }
}
