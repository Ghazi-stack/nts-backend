<?php

namespace App\Services;

use App\Models\StorePaymentMethod;
use App\Models\StoreStripeCurrencyConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class StripeCurrencyConnectionService
{
    public function __construct(
        private StripeCurrencyConnectionResolver $resolver
    ) {}

    public function connect(
        int $storeId,
        string $currency,
        array $oauthData,
        ?array $accountStatus = null
    ): StoreStripeCurrencyConnection {
        $currency = strtoupper(trim($currency));
        $accountId = $oauthData['stripe_user_id'] ?? null;
        $livemode = $oauthData['livemode'] ?? null;

        if (!is_string($accountId)
            || !str_starts_with($accountId, 'acct_')
            || !is_string($oauthData['access_token'] ?? null)
            || $oauthData['access_token'] === ''
            || !is_bool($livemode)) {
            throw new RuntimeException('Stripe returned incomplete connection details.');
        }

        $centralStore = $this->resolver->centralStoreForTenantId($storeId);
        if (!$centralStore) {
            throw new RuntimeException('Active store not found.');
        }

        $existingAccount = DB::connection('central')
            ->table('stripe_currency_accounts')
            ->where('stripe_account_id', $accountId)
            ->where('is_active', true)
            ->first();

        if ($existingAccount && ((int) $existingAccount->store_id !== (int) $centralStore->id
            || strtoupper((string) $existingAccount->currency) !== $currency
            || (bool) $existingAccount->livemode !== $livemode)) {
            throw new RuntimeException('This Stripe account is already associated with another store.');
        }

        $method = StorePaymentMethod::forStore($storeId)
            ->where('method_code', 'stripe')
            ->first();
        $previousTenantConnection = DB::connection('tenant')
            ->table('store_stripe_currency_connections')
            ->where('store_id', $storeId)
            ->where('currency', $currency)
            ->first();

        $connection = DB::connection('tenant')->transaction(function () use (
            $storeId,
            $currency,
            $oauthData,
            $livemode,
            $method,
            $accountStatus
        ) {
            $connection = StoreStripeCurrencyConnection::forStore($storeId)
                ->forCurrency($currency)
                ->lockForUpdate()
                ->first();

            $legacyEntry = $this->legacyEntry($method, $currency, $storeId);
            $configuration = $connection?->configuration
                ?? $this->settingsFromLegacy($legacyEntry, $method, $storeId, $currency);
            $isLegacyGlobal = !array_key_exists('currencySettings', $method->configuration ?? []);
            $enabled = $connection
                ? (bool) $connection->is_enabled
                : (bool) ($legacyEntry['isEnabled'] ?? ($method && $isLegacyGlobal && $this->resolver->defaultCurrency($storeId) === $currency
                    ? $method->is_enabled
                    : false));

            $connection ??= new StoreStripeCurrencyConnection([
                'store_id' => $storeId,
                'currency' => $currency,
            ]);

            $connection->fill([
                'stripe_account_id' => $oauthData['stripe_user_id'],
                'connection_type' => $oauthData['connection_type'] ?? 'standard',
                'livemode' => $livemode,
                'is_connected' => true,
                'is_enabled' => $enabled,
                'is_configured' => true,
                'configuration' => $configuration,
                'available_countries' => $connection->available_countries
                    ?? ($legacyEntry['available_countries'] ?? null)
                    ?? $method?->available_countries,
                'account_status' => $accountStatus,
                'credentials' => [
                    'connection_type' => $oauthData['connection_type'] ?? 'standard',
                    'stripe_user_id' => $oauthData['stripe_user_id'],
                    'access_token' => $oauthData['access_token'],
                    'refresh_token' => $oauthData['refresh_token'] ?? null,
                    'publishable_key' => $oauthData['stripe_publishable_key'] ?? null,
                    'scope' => $oauthData['scope'] ?? 'read_write',
                    'token_type' => $oauthData['token_type'] ?? 'bearer',
                    'livemode' => $livemode,
                ],
                'connected_at' => now(),
            ]);
            $connection->save();

            return $connection->fresh();
        });

        try {
        DB::connection('central')->transaction(function () use (
            $centralStore,
            $currency,
            $accountId,
            $livemode,
            $oauthData,
            $storeId
        ) {
            $duplicate = DB::connection('central')
                ->table('stripe_currency_accounts')
                ->where('stripe_account_id', $accountId)
                ->where('store_id', '!=', $centralStore->id)
                ->exists();

            if ($duplicate) {
                throw new RuntimeException('This Stripe account is already associated with another store.');
            }

            DB::connection('central')
                ->table('stripe_currency_accounts')
                ->where('store_id', $centralStore->id)
                ->where('currency', $currency)
                ->where('is_active', true)
                ->update(['is_active' => false, 'updated_at' => now()]);

            $existing = DB::connection('central')
                ->table('stripe_currency_accounts')
                ->where('stripe_account_id', $accountId)
                ->first();

            if ($existing) {
                if (strtoupper((string) $existing->currency) !== $currency
                    || (bool) $existing->livemode !== $livemode) {
                    throw new RuntimeException('This Stripe account is already associated with a different currency or environment.');
                }
                DB::connection('central')
                    ->table('stripe_currency_accounts')
                    ->where('id', $existing->id)
                    ->update([
                        'store_id' => $centralStore->id,
                        'currency' => $currency,
                        'connection_type' => $oauthData['connection_type'] ?? 'standard',
                        'livemode' => $livemode,
                        'is_active' => true,
                        'connected_at' => now(),
                        'updated_at' => now(),
                    ]);
            } else {
                DB::connection('central')->table('stripe_currency_accounts')->insert([
                    'store_id' => $centralStore->id,
                    'currency' => $currency,
                    'stripe_account_id' => $accountId,
                    'connection_type' => $oauthData['connection_type'] ?? 'standard',
                    'livemode' => $livemode,
                    'is_active' => true,
                    'connected_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Keep the singular legacy registry reference aligned only for
            // the store's default currency. Additional currencies must never
            // replace that legacy account reference.
            if ($this->resolver->defaultCurrency($storeId) === $currency) {
                DB::connection('central')->table('stores')
                    ->where('id', $centralStore->id)
                    ->update([
                        'stripe_account_id' => $accountId,
                        'stripe_livemode' => $livemode,
                        'stripe_connected_at' => now(),
                        'updated_at' => now(),
                    ]);
            }
        });
        } catch (\Throwable $exception) {
            // Tenant and central databases cannot share a transaction. If the
            // central association fails, restore the tenant row to its exact
            // prior state (including its encrypted credential payload).
            DB::connection('tenant')->transaction(function () use ($storeId, $currency, $previousTenantConnection) {
                $query = DB::connection('tenant')->table('store_stripe_currency_connections')
                    ->where('store_id', $storeId)->where('currency', $currency);
                if ($previousTenantConnection) {
                    $query->update((array) $previousTenantConnection);
                } else {
                    $query->delete();
                }
            });
            throw $exception;
        }

        return $connection;
    }

    public function disconnect(int $storeId, string $currency): void
    {
        $currency = strtoupper(trim($currency));
        $connection = StoreStripeCurrencyConnection::forStore($storeId)
            ->forCurrency($currency)
            ->first();

        if (!$connection || !$connection->is_connected) {
            return;
        }

        $account = $this->resolver->resolve($storeId, $currency);
        if (!$account) {
            throw new RuntimeException('Connected Stripe currency account could not be resolved.');
        }

        $stripeConfig = config("services.stripe.connect.{$account['environment']}", []);
        $secret = $stripeConfig['secret'] ?? null;
        $clientId = $stripeConfig['client_id'] ?? null;
        if (!$secret || !$clientId) {
            throw new RuntimeException('Stripe platform configuration is incomplete.');
        }

        $response = Http::withBasicAuth($secret, '')
            ->asForm()
            ->timeout(30)
            ->post('https://connect.stripe.com/oauth/deauthorize', [
                'client_id' => $clientId,
                'stripe_user_id' => $account['stripeAccountId'],
            ]);

        if (!$response->successful()) {
            Log::error('Stripe currency deauthorization failed', [
                'store_id' => $storeId,
                'currency' => $currency,
                'environment' => $account['environment'],
                'status' => $response->status(),
            ]);
            throw new RuntimeException('Stripe could not revoke this currency connection.');
        }

        DB::connection('tenant')->transaction(function () use ($connection) {
            $connection->credentials = null;
            $connection->stripe_account_id = null;
            $connection->is_connected = false;
            $connection->is_enabled = false;
            $connection->is_configured = false;
            $connection->save();
        });

        DB::connection('central')->table('stripe_currency_accounts')
            ->where('store_id', $account['centralStoreId'] ?? 0)
            ->where('currency', $currency)
            ->where('stripe_account_id', $account['stripeAccountId'])
            ->update(['is_active' => false, 'updated_at' => now()]);

        $centralStore = $this->resolver->centralStoreForTenantId($storeId);
        if ($centralStore
            && hash_equals((string) ($centralStore->stripe_account_id ?? ''), $account['stripeAccountId'])) {
            DB::connection('central')->table('stores')
                ->where('id', $centralStore->id)
                ->update([
                    'stripe_account_id' => null,
                    'stripe_livemode' => null,
                    'stripe_connected_at' => null,
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * Store a refreshed capability snapshot on every tenant currency
     * connection currently using this account (account.updated webhook).
     */
    public function recordAccountStatus(int $storeId, string $accountId, array $status): int
    {
        $updated = 0;
        StoreStripeCurrencyConnection::forStore($storeId)
            ->where('stripe_account_id', $accountId)
            ->where('is_connected', true)
            ->get()
            ->each(function (StoreStripeCurrencyConnection $connection) use ($status, &$updated) {
                $previous = $connection->account_status ?? [];
                // CountrySpec currencies are only re-read on reconnect; keep
                // them while the account's country is unchanged.
                if (($status['supportedCurrencies'] ?? null) === null
                    && ($previous['country'] ?? null) === ($status['country'] ?? null)) {
                    $status['supportedCurrencies'] = $previous['supportedCurrencies'] ?? null;
                }
                $connection->account_status = $status;
                $connection->save();
                $updated++;
            });

        return $updated;
    }

    /**
     * The merchant revoked the platform's access in Stripe
     * (account.application.deauthorized). Access is already gone, so the
     * local connection is closed without calling Stripe. Historical payment
     * snapshots are not touched.
     */
    public function markRevoked(int $storeId, string $accountId): int
    {
        $connections = StoreStripeCurrencyConnection::forStore($storeId)
            ->where('stripe_account_id', $accountId)
            ->get();

        DB::connection('tenant')->transaction(function () use ($connections) {
            foreach ($connections as $connection) {
                $connection->credentials = null;
                $connection->stripe_account_id = null;
                $connection->is_connected = false;
                $connection->is_enabled = false;
                $connection->is_configured = false;
                $connection->account_status = null;
                $connection->save();
            }
        });

        // Pre-registry stores kept the account on the stripe payment method.
        $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
        if ($method && hash_equals((string) (($method->credentials ?? [])['stripe_user_id'] ?? ''), $accountId)) {
            app(PaymentSettingsService::class)->disconnectStripeAccount($storeId);
        }

        $centralStore = $this->resolver->centralStoreForTenantId($storeId);
        if ($centralStore) {
            DB::connection('central')->table('stripe_currency_accounts')
                ->where('store_id', $centralStore->id)
                ->where('stripe_account_id', $accountId)
                ->update(['is_active' => false, 'updated_at' => now()]);

            if (hash_equals((string) ($centralStore->stripe_account_id ?? ''), $accountId)) {
                DB::connection('central')->table('stores')
                    ->where('id', $centralStore->id)
                    ->update([
                        'stripe_account_id' => null,
                        'stripe_livemode' => null,
                        'stripe_connected_at' => null,
                        'updated_at' => now(),
                    ]);
            }
        }

        return $connections->count();
    }

    private function legacyEntry(?StorePaymentMethod $method, string $currency, int $storeId): array
    {
        if (!$method) {
            return [];
        }

        $configuration = $method->configuration ?? [];
        $currencySettings = $configuration['currencySettings'] ?? [];
        if (is_array($currencySettings)
            && isset($currencySettings[$currency])
            && is_array($currencySettings[$currency])) {
            return $currencySettings[$currency];
        }

        if (!array_key_exists('currencySettings', $configuration)
            && $this->resolver->defaultCurrency($storeId) === $currency) {
            return $configuration;
        }

        return [];
    }

    private function settingsFromLegacy(
        array $legacyEntry,
        ?StorePaymentMethod $method,
        int $storeId,
        string $currency
    ): array {
        if ($legacyEntry) {
            $settings = $legacyEntry;
        } elseif ($method
            && !array_key_exists('currencySettings', $method->configuration ?? [])
            && $this->resolver->defaultCurrency($storeId) === $currency) {
            $settings = $method->configuration ?? [];
        } else {
            $settings = [];
        }

        unset(
            $settings['isEnabled'],
            $settings['isConfigured'],
            $settings['available_countries'],
            $settings['connection_type'],
            $settings['account_id'],
            $settings['livemode'],
            $settings['currencySettings']
        );

        return $settings;
    }
}
