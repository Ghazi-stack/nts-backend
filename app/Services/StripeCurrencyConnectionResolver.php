<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\Payment;
use App\Models\StorePaymentMethod;
use App\Models\StoreStripeCurrencyConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Resolves a Stripe account by the active store and transaction currency. */
class StripeCurrencyConnectionResolver
{
    public function resolve(int $storeId, string $currency): ?array
    {
        $currency = strtoupper(trim($currency));
        $centralStore = $this->centralStoreForTenantId($storeId);

        if (!$centralStore) {
            return null;
        }

        $tenantConnection = StoreStripeCurrencyConnection::forStore($storeId)
            ->forCurrency($currency)
            ->first();

        $centralConnection = DB::connection('central')
            ->table('stripe_currency_accounts')
            ->where('store_id', $storeId)
            ->where('currency', $currency)
            ->where('is_active', true)
            ->first();

        if ($tenantConnection && !$tenantConnection->is_connected && !$centralConnection) {
            return null;
        }
        if ($tenantConnection || $centralConnection) {
            if (!$tenantConnection || !$centralConnection) {
                throw new RuntimeException(
                    'Stripe currency connection is inconsistent between central and tenant storage.'
                );
            }

            return $this->validatedConnection(
                $tenantConnection,
                $centralConnection,
                $centralStore,
                $storeId,
                $currency
            );
        }

        return $this->resolveLegacyDefaultConnection(
            $storeId,
            $centralStore,
            $currency
        );
    }

    public function resolveForRequest(Request $request, string $currency): ?array
    {
        $identity = app(StoreIdentity::class);
        $centralStore = $identity->storeForRequest($request);

        if (!$centralStore) {
            throw new RuntimeException('Active store not found.');
        }

        $storeId = $identity->storeId($centralStore);
        if ($storeId === null) {
            throw new RuntimeException('The store has no store ID (legacy_store_id).');
        }

        return $this->resolve($storeId, $currency);
    }

    /**
     * Resolve the immutable account snapshot saved with a payment. This does
     * not select whichever account is currently connected to the currency.
     */
    public function resolveForPayment(Payment $payment): ?array
    {
        $order = $payment->order;
        if (!$order || !$order->store_id) {
            return null;
        }

        $storeId = (int) $order->store_id;
        $centralStore = $this->centralStoreForTenantId($storeId);
        if (!$centralStore) {
            return null;
        }

        $accountId = $payment->stripe_account_id;
        $paymentCurrency = strtoupper((string) ($payment->stripe_currency ?? ''));
        $orderCurrency = strtoupper((string) ($order->currency_code ?? ''));
        if ($paymentCurrency !== '' && $orderCurrency !== '' && $paymentCurrency !== $orderCurrency) {
            throw new RuntimeException('Payment Stripe currency snapshot does not match its order currency.');
        }
        $currency = $paymentCurrency ?: $orderCurrency;
        $livemode = $payment->stripe_livemode;

        if (!$accountId) {
            // Existing payments predate per-payment account snapshots. They
            // remain tied to the legacy store account and its default currency.
            $legacy = $this->resolveLegacyDefaultConnection(
                $storeId,
                $centralStore,
                $currency
            );

            return $legacy;
        }

        $centralAccount = DB::connection('central')
            ->table('stripe_currency_accounts')
            ->where('store_id', $storeId)
            ->where('stripe_account_id', $accountId)
            ->first();

        if ($centralAccount) {
            if ((bool) $centralAccount->livemode !== (bool) $livemode) {
                throw new RuntimeException(
                    'Payment Stripe account snapshot does not match its central environment association.'
                );
            }

            return [
                'storeId' => $storeId,
                'currency' => $currency,
                'stripeAccountId' => $accountId,
                'livemode' => (bool) $livemode,
                'environment' => $livemode ? 'live' : 'sandbox',
                'connectionType' => $centralAccount->connection_type,
                'isConnected' => (bool) $centralAccount->is_active,
                'isEnabled' => true,
                'isConfigured' => true,
                'legacy' => false,
            ];
        }

        // Before the registry migration, the central stores row was the only
        // account association. Permit it only when the snapshot matches it.
        if (
            hash_equals((string) ($centralStore->stripe_account_id ?? ''), (string) $accountId) &&
            (bool) $centralStore->stripe_livemode === (bool) $livemode
        ) {
            return [
                'storeId' => $storeId,
                'currency' => $currency,
                'stripeAccountId' => $accountId,
                'livemode' => (bool) $livemode,
                'environment' => $livemode ? 'live' : 'sandbox',
                'connectionType' => 'standard',
                'isConnected' => true,
                'isEnabled' => true,
                'isConfigured' => true,
                'legacy' => true,
            ];
        }

        // A disconnected or replaced connection's records are deleted, so the
        // payment's own snapshot (written by this backend in this store's
        // tenant database) identifies its account - unless that account is
        // now registered to another store.
        $registeredElsewhere = DB::connection('central')
            ->table('stripe_currency_accounts')
            ->where('stripe_account_id', $accountId)
            ->where('store_id', '!=', $storeId)
            ->exists();

        if (!$registeredElsewhere && $livemode !== null && $currency !== ''
            && str_starts_with((string) $accountId, 'acct_')) {
            return [
                'storeId' => $storeId,
                'currency' => $currency,
                'stripeAccountId' => $accountId,
                'livemode' => (bool) $livemode,
                'environment' => $livemode ? 'live' : 'sandbox',
                'connectionType' => null,
                'isConnected' => false,
                'isEnabled' => false,
                'isConfigured' => false,
                'legacy' => false,
            ];
        }

        throw new RuntimeException(
            'Payment Stripe account is not associated with this store.'
        );
    }

    public function defaultCurrency(int $storeId): ?string
    {
        $defaults = Currency::where('store_id', $storeId)
            ->where('enabled', true)
            ->where('is_default', true)
            ->get();

        if ($defaults->count() > 1) {
            return null;
        }
        if ($defaults->count() === 1) {
            return strtoupper((string) $defaults->first()->code);
        }

        $transactional = Currency::where('store_id', $storeId)
            ->where('enabled', true)
            ->where('is_transactional', true)
            ->orderBy('id')
            ->get();

        return $transactional->count() === 1
            ? strtoupper((string) $transactional->first()->code)
            : null;
    }

    /**
     * Active central store row for a store ID. The store ID is
     * stores.legacy_store_id only (see StoreIdentity); central stores.id is
     * never matched, so overlapping primary keys cannot select another store.
     */
    public function centralStoreForTenantId(int $storeId): ?object
    {
        return app(StoreIdentity::class)->storeForStoreId($storeId);
    }

    private function validatedConnection(
        StoreStripeCurrencyConnection $tenantConnection,
        object $centralConnection,
        object $centralStore,
        int $storeId,
        string $currency
    ): ?array {
        $credentials = $tenantConnection->credentials ?? [];

        if (
            !$tenantConnection->is_connected ||
            empty($tenantConnection->stripe_account_id) ||
            empty($credentials['stripe_user_id']) ||
            !hash_equals(
                (string) $tenantConnection->stripe_account_id,
                (string) $credentials['stripe_user_id']
            )
        ) {
            return null;
        }

        if (
            (int) $centralConnection->store_id !== $storeId ||
            strtoupper((string) $centralConnection->currency) !== $currency ||
            !hash_equals(
                (string) $centralConnection->stripe_account_id,
                (string) $tenantConnection->stripe_account_id
            ) ||
            (bool) $centralConnection->livemode !== (bool) $tenantConnection->livemode ||
            (bool) ($credentials['livemode'] ?? false) !== (bool) $tenantConnection->livemode
        ) {
            throw new RuntimeException(
                'Stripe account configuration does not match its central store/currency association.'
            );
        }

        return [
            'storeId' => $storeId,
            'currency' => $currency,
            'stripeAccountId' => $tenantConnection->stripe_account_id,
            'livemode' => (bool) $tenantConnection->livemode,
            'environment' => $tenantConnection->livemode ? 'live' : 'sandbox',
            'connectionType' => $tenantConnection->connection_type,
            'credentials' => $credentials,
            'configuration' => $tenantConnection->configuration ?? [],
            'availableCountries' => $tenantConnection->available_countries,
            'accountStatus' => $tenantConnection->account_status,
            'isConnected' => true,
            'isEnabled' => (bool) $tenantConnection->is_enabled,
            'isConfigured' => (bool) $tenantConnection->is_configured,
            'legacy' => false,
        ];
    }

    private function resolveLegacyDefaultConnection(
        int $storeId,
        object $centralStore,
        string $currency
    ): ?array {
        $method = StorePaymentMethod::forStore($storeId)
            ->where('method_code', 'stripe')
            ->first();

        if (!$method) {
            return null;
        }

        $storedConfiguration = $method->configuration ?? [];

        if ($this->defaultCurrency($storeId) !== $currency) {
            return null;
        }

        $credentials = $method->credentials ?? [];
        $accountId = (string) ($credentials['stripe_user_id'] ?? '');

        if (
            $accountId === '' ||
            empty($credentials['access_token']) ||
            empty($centralStore->stripe_account_id) ||
            !hash_equals((string) $centralStore->stripe_account_id, $accountId) ||
            !array_key_exists('livemode', $credentials) ||
            (bool) $credentials['livemode'] !== (bool) $centralStore->stripe_livemode
        ) {
            return null;
        }

        // An account registered to a currency in stripe_currency_accounts
        // belongs to that mapping (stripe_account_id is unique there): it is
        // never also used as the store-wide account for another currency,
        // e.g. after the default currency changed.
        if (DB::connection('central')->table('stripe_currency_accounts')
            ->where('stripe_account_id', $accountId)
            ->exists()) {
            return null;
        }

        return [
            'storeId' => $storeId,
            'currency' => $currency,
            'stripeAccountId' => $accountId,
            'livemode' => (bool) $credentials['livemode'],
            'environment' => $credentials['livemode'] ? 'live' : 'sandbox',
            'connectionType' => $credentials['connection_type'] ?? 'standard',
            'credentials' => $credentials,
            'configuration' => $storedConfiguration['currencySettings'][$currency] ?? $storedConfiguration,
            'availableCountries' => $method->available_countries,
            'isConnected' => true,
            'isEnabled' => (bool) ($storedConfiguration['currencySettings'][$currency]['isEnabled'] ?? $method->is_enabled),
            'isConfigured' => (bool) ($storedConfiguration['currencySettings'][$currency]['isConfigured'] ?? $method->is_configured),
            'legacy' => true,
        ];
    }
}
