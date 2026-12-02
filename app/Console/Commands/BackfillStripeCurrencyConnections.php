<?php

namespace App\Console\Commands;

use App\Models\StorePaymentMethod;
use App\Models\StoreStripeCurrencyConnection;
use App\Services\StripeCurrencyConnectionResolver;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class BackfillStripeCurrencyConnections extends Command
{
    protected $signature = 'stripe:backfill-currency-connections {--dry-run : Report eligible legacy connections without writing data}';
    protected $description = 'Associate legacy Stripe Connect accounts with each store default/sole transactional currency.';

    public function handle(TenantCredentialResolver $tenantResolver, StripeCurrencyConnectionResolver $resolver): int
    {
        $stores = DB::connection('central')->table('stores')->where('provisioning_status', 'active')->whereNotNull('store_hash')->get();
        $failures = 0;

        foreach ($stores as $centralStore) {
            $tenantConnection = null;
            $centralMapping = null;
            $accountId = null;
            $currency = null;
            $livemode = null;
            $action = 'fail';
            $reason = 'Tenant could not be resolved.';

            try {
                $tenantStore = $tenantResolver->connectByStoreHash($centralStore->store_hash);
                // Store ID = stores.legacy_store_id; stores.id is never a store ID.
                $storeId = app(\App\Services\StoreIdentity::class)->storeId($centralStore);
                if ($storeId === null) {
                    throw new \RuntimeException('The store has no store ID (legacy_store_id).');
                }
                $currency = $resolver->defaultCurrency($storeId);
                $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
                $credentials = $method?->credentials ?? [];
                $accountId = $credentials['stripe_user_id'] ?? null;
                $livemode = array_key_exists('livemode', $credentials) ? (bool) $credentials['livemode'] : null;
                $tenantConnection = StoreStripeCurrencyConnection::forStore($storeId)
                    ->when($currency !== null, fn ($query) => $query->forCurrency($currency))
                    ->first();
                $centralMapping = $accountId
                    ? DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', $accountId)->first()
                    : null;

                if (!$currency) {
                    $action = 'skip';
                    $reason = 'No unambiguous enabled default or sole transactional currency.';
                } elseif (!$method || !$accountId || empty($credentials['access_token']) || empty($centralStore->stripe_account_id)) {
                    $action = 'skip';
                    $reason = 'Legacy tenant credentials or central account reference are missing.';
                } elseif (!hash_equals((string) $centralStore->stripe_account_id, (string) $accountId)
                    || !array_key_exists('livemode', $credentials)
                    || $livemode !== (bool) $centralStore->stripe_livemode) {
                    $action = 'fail';
                    $reason = 'Legacy tenant and central Stripe account ID/livemode do not match.';
                } else {
                    $entry = $method->configuration['currencySettings'][$currency] ?? null;
                    if (!is_array($entry)) {
                        if (array_key_exists('currencySettings', $method->configuration ?? [])) {
                            $action = 'skip';
                            $reason = "Legacy Stripe settings have no {$currency} currency entry.";
                        } else {
                            $entry = $method->configuration ?? [];
                        }
                    }

                    if ($action === 'fail' && $reason === 'Tenant could not be resolved.') {
                        $enabled = (bool) ($entry['isEnabled'] ?? $method->is_enabled);
                        $configured = (bool) ($entry['isConfigured'] ?? $method->is_configured);
                        $countries = $entry['available_countries'] ?? $method->available_countries;
                        unset($entry['currencySettings'], $entry['stripeLifecycle'], $entry['isEnabled'], $entry['isConfigured'], $entry['available_countries']);

                        if ($tenantConnection && (!hash_equals((string) $tenantConnection->stripe_account_id, (string) $accountId)
                            || (bool) $tenantConnection->livemode !== $livemode)) {
                            $action = 'fail';
                            $reason = 'Existing tenant currency connection has a different account ID or livemode.';
                        } else {
                            if ($centralMapping && ((int) $centralMapping->store_id !== $storeId
                                || strtoupper((string) $centralMapping->currency) !== $currency
                                || (bool) $centralMapping->livemode !== $livemode)) {
                                $action = 'fail';
                                $reason = 'Central account ID is already associated with a different store, currency, or livemode.';
                            } else {
                                $activeOtherMapping = DB::connection('central')->table('stripe_currency_accounts')
                                    ->where('store_id', $storeId)->where('currency', $currency)
                                    ->where('stripe_account_id', '!=', $accountId)->exists();
                                if ($activeOtherMapping) {
                                    $action = 'fail';
                                    $reason = 'A different central account already owns this store currency (one record per store currency).';
                                } else {
                                    $action = $centralMapping && !(bool) $centralMapping->is_active
                                        ? 'update'
                                        : ((!$tenantConnection || !$centralMapping) ? 'create' : 'skip');
                                    $reason = $action === 'update'
                                        ? 'Reactivate matching inactive central mapping and reconcile the tenant connection.'
                                        : ($action === 'skip' ? 'Matching tenant and active central records already exist.' : 'Create missing records or complete a partial prior run.');

                                    $this->snapshotStripePayments($storeId, $accountId, $livemode, $currency);

                                    if (!$this->option('dry-run')) {
                                        if (!$tenantConnection) {
                                            StoreStripeCurrencyConnection::create([
                                                'store_id' => $storeId, 'currency' => $currency, 'stripe_account_id' => $accountId,
                                                'connection_type' => $credentials['connection_type'] ?? 'standard', 'livemode' => $livemode,
                                                'is_connected' => true, 'is_enabled' => $enabled, 'is_configured' => $configured,
                                                'configuration' => $entry, 'available_countries' => $countries,
                                                'credentials' => $credentials, 'connected_at' => $centralStore->stripe_connected_at ?? now(),
                                            ]);
                                        }
                                        if ($centralMapping) {
                                            if (!(bool) $centralMapping->is_active) {
                                                DB::connection('central')->table('stripe_currency_accounts')->where('id', $centralMapping->id)->update([
                                                    'is_active' => true, 'updated_at' => now(),
                                                ]);
                                            }
                                        } else {
                                            DB::connection('central')->table('stripe_currency_accounts')->insert([
                                                'store_id' => $storeId, 'currency' => $currency, 'stripe_account_id' => $accountId,
                                                'connection_type' => $credentials['connection_type'] ?? 'standard', 'livemode' => $livemode,
                                                'is_active' => true, 'connected_at' => $centralStore->stripe_connected_at ?? now(),
                                                'created_at' => now(), 'updated_at' => now(),
                                            ]);
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            } catch (Throwable $exception) {
                Log::error('Stripe currency backfill store operation failed.', [
                    'store_hash' => $centralStore->store_hash,
                    'exception_class' => get_class($exception),
                ]);
                $reason = 'Operation failed. Check application logs for the store-scoped diagnostic.';
                $action = 'fail';
            } finally {
                $this->line(json_encode([
                    'storeId' => $centralStore->legacy_store_id ?? null,
                    'storeHash' => $centralStore->store_hash,
                    'currency' => $currency,
                    'existingStripeAccountId' => $accountId,
                    'livemode' => $livemode,
                    'tenantConnectionExists' => (bool) $tenantConnection,
                    'centralMappingExists' => (bool) $centralMapping,
                    'centralMappingActive' => $centralMapping ? (bool) $centralMapping->is_active : null,
                    'action' => $action,
                    'reason' => $reason,
                ], JSON_UNESCAPED_SLASHES));
                if ($action === 'fail') $failures++;
                $tenantResolver->disconnect();
            }
        }

        if ($this->option('dry-run')) $this->comment('Dry run only. No tenant or central records were written.');
        return $failures ? self::FAILURE : self::SUCCESS;
    }

    private function snapshotStripePayments(int $storeId, string $accountId, bool $livemode, string $currency): void
    {
        $payments = DB::connection('tenant')->table('payments')
            ->join('orders', 'payments.order_id', '=', 'orders.id')
            ->where('orders.store_id', $storeId)
            ->whereNotNull('payments.stripe_session_id')
            ->select('payments.id', 'payments.stripe_session_id', 'payments.stripe_account_id', 'payments.stripe_livemode', 'payments.stripe_currency')
            ->get();

        foreach ($payments as $payment) {
            if (!preg_match('/^pi_[A-Za-z0-9]+$/', (string) $payment->stripe_session_id)) {
                $this->warn("Manual reconciliation required for payment {$payment->id}: identifier type is not a verified PaymentIntent.");
                continue;
            }
            $orderCurrency = strtoupper((string) DB::connection('tenant')->table('orders')
                ->join('payments', 'payments.order_id', '=', 'orders.id')
                ->where('payments.id', $payment->id)->value('orders.currency_code'));
            if ($orderCurrency !== strtoupper($currency)) {
                $this->warn("Manual reconciliation required for payment {$payment->id}: order currency {$orderCurrency} does not match legacy account currency {$currency}.");
                continue;
            }
            if ($payment->stripe_account_id !== null && (!hash_equals((string) $payment->stripe_account_id, $accountId)
                || (bool) $payment->stripe_livemode !== $livemode
                || strtoupper((string) $payment->stripe_currency) !== $orderCurrency)) {
                $this->warn("Manual reconciliation required for payment {$payment->id}: existing Stripe account snapshot conflicts with the intended mapping.");
                continue;
            }
            if ($payment->stripe_account_id === null && !$this->option('dry-run')) {
                DB::connection('tenant')->table('payments')->where('id', $payment->id)->whereNull('stripe_account_id')->update([
                    'stripe_account_id' => $accountId,
                    'stripe_livemode' => $livemode,
                    'stripe_currency' => $orderCurrency,
                ]);
            }
        }
    }
}
