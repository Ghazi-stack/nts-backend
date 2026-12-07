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

        // One account belongs to one store currency. The same account may be
        // reconnected to that currency, including in the other environment.
        $existingAccount = DB::connection('central')
            ->table('stripe_currency_accounts')
            ->where('stripe_account_id', $accountId)
            ->first();

        if ($existingAccount && (int) $existingAccount->store_id !== $storeId) {
            throw new RuntimeException('This Stripe account is already associated with another store.');
        }
        if ($existingAccount && strtoupper((string) $existingAccount->currency) !== $currency) {
            throw new RuntimeException('This Stripe account is already connected to another currency of this store.');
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
                ->where('store_id', '!=', $storeId)
                ->exists();

            if ($duplicate) {
                throw new RuntimeException('This Stripe account is already associated with another store.');
            }

            $sameAccountElsewhere = DB::connection('central')
                ->table('stripe_currency_accounts')
                ->where('stripe_account_id', $accountId)
                ->where(fn ($query) => $query->where('store_id', '!=', $storeId)
                    ->orWhere('currency', '!=', $currency))
                ->exists();

            if ($sameAccountElsewhere) {
                throw new RuntimeException('This Stripe account is already associated with a different store or currency.');
            }

            // Exactly one record per store currency: reconnecting (another
            // account, or the other environment) updates it in place.
            $rows = DB::connection('central')
                ->table('stripe_currency_accounts')
                ->where('store_id', $storeId)
                ->where('currency', $currency)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $existing = $rows->firstWhere('stripe_account_id', $accountId) ?? $rows->first();

            if ($existing) {
                DB::connection('central')
                    ->table('stripe_currency_accounts')
                    ->where('store_id', $storeId)
                    ->where('currency', $currency)
                    ->where('id', '!=', $existing->id)
                    ->delete();
                DB::connection('central')
                    ->table('stripe_currency_accounts')
                    ->where('id', $existing->id)
                    ->update([
                        'stripe_account_id' => $accountId,
                        'connection_type' => $oauthData['connection_type'] ?? 'standard',
                        'livemode' => $livemode,
                        'is_active' => true,
                        'connected_at' => now(),
                        'updated_at' => now(),
                    ]);
            } else {
                DB::connection('central')->table('stripe_currency_accounts')->insert([
                    'store_id' => $storeId,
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
                    ->where('legacy_store_id', $storeId)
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

        // Activate this currency's settings only if Stripe confirms the
        // account can charge in it (and the user has not disabled it).
        $this->syncActivation($storeId, $currency, $accountStatus, true);

        // Connected or reconnected: check every payment option's
        // eligibility (domain, configuration, capabilities) after the
        // response, read-only.
        try {
            app(StripeWalletEligibilityRefresher::class)->schedule($storeId, $currency, [
                'stripeAccountId' => $connection->stripe_account_id,
                'environment' => $connection->livemode ? 'live' : 'sandbox',
            ], true);
        } catch (\Throwable) {
            // Never fails the connection; the next read schedules it again.
        }

        return $connection->fresh();
    }

    public function disconnect(int $storeId, string $currency): void
    {
        $currency = strtoupper(trim($currency));
        $connection = StoreStripeCurrencyConnection::forStore($storeId)
            ->forCurrency($currency)
            ->first();

        $accountId = null;
        if ($connection && $connection->is_connected && !empty($connection->stripe_account_id)) {
            // Revoke the account this store's own currency record holds.
            $accountId = (string) $connection->stripe_account_id;
            $credentials = $connection->credentials ?? [];
            if (!hash_equals($accountId, (string) ($credentials['stripe_user_id'] ?? ''))) {
                throw new RuntimeException('Connected Stripe currency account could not be resolved.');
            }
            $this->deauthorize($accountId, $connection->livemode ? 'live' : 'sandbox', $storeId, $currency);
        }

        $this->removeConnection($storeId, $currency, $accountId);
    }

    /**
     * Remove the store-level (pre-registry) Stripe OAuth credentials kept on
     * the stripe payment method: revoke the account at Stripe unless one of
     * this store's currency connections still uses it, then clear the
     * credentials, the account fields in its configuration and the central
     * stores.stripe_* reference. Idempotent; a failed revocation throws so
     * the disable can be retried. Payments keep their own snapshots.
     *
     * @return bool whether store-level credentials were present
     */
    public function revokeStoreLevelAccount(int $storeId): bool
    {
        $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
        $credentials = $method?->credentials ?? [];
        if (!$method || $credentials === []) {
            return false;
        }

        $accountId = (string) ($credentials['stripe_user_id'] ?? '');
        if ($accountId !== '' && !empty($credentials['access_token'])) {
            $stillUsed = StoreStripeCurrencyConnection::forStore($storeId)
                ->where('stripe_account_id', $accountId)
                ->where('is_connected', true)
                ->exists();
            $environment = !empty($credentials['livemode']) ? 'live' : 'sandbox';
            $connectConfigured = filled(config("services.stripe.connect.{$environment}.secret"))
                && filled(config("services.stripe.connect.{$environment}.client_id"));
            if (!$stillUsed && $connectConfigured) {
                $this->deauthorize($accountId, $environment, $storeId, null);
            } elseif (!$stillUsed) {
                // Legacy platform mode without Connect configured: nothing to
                // revoke with. The credentials are still removed locally.
                Log::warning('Store-level Stripe credentials removed without Stripe revocation (Connect not configured).', [
                    'store_id' => $storeId,
                    'environment' => $environment,
                ]);
            }
        }

        DB::connection('tenant')->transaction(function () use ($storeId) {
            $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->lockForUpdate()->first();
            if (!$method) {
                return;
            }
            $configuration = $method->configuration ?? [];
            unset($configuration['account_id'], $configuration['connection_type'], $configuration['livemode']);
            $method->credentials = null;
            $method->configuration = $configuration;
            $method->save();
        });

        if ($accountId !== '') {
            DB::connection('central')->table('stores')
                ->where('legacy_store_id', $storeId)
                ->where('stripe_account_id', $accountId)
                ->update([
                    'stripe_account_id' => null,
                    'stripe_livemode' => null,
                    'stripe_connected_at' => null,
                    'updated_at' => now(),
                ]);
        }

        return true;
    }

    /** Revoke the platform's access to a connected account (Stripe OAuth deauthorize). */
    private function deauthorize(string $accountId, string $environment, int $storeId, ?string $currency): void
    {
        $stripeConfig = config("services.stripe.connect.{$environment}", []);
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
                'stripe_user_id' => $accountId,
            ]);

        if (!$response->successful()) {
            Log::error('Stripe currency deauthorization failed', [
                'store_id' => $storeId,
                'currency' => $currency,
                'environment' => $environment,
                'status' => $response->status(),
            ]);
            throw new RuntimeException('Stripe could not revoke this currency connection.');
        }
    }

    /**
     * Connection-to-configuration lifecycle for one store currency.
     *
     * - Connecting (or reconnecting) activates the currency's Stripe settings
     *   only when Stripe confirms the account can charge in it (charges
     *   enabled, card payments active, currency supported). Credentials alone
     *   never make it configured.
     * - Saved settings (transaction type, statement descriptor, payment
     *   options, countries) are kept; card is enabled when no payment option
     *   was ever chosen.
     * - Not chargeable yet (e.g. a new test account): the currency stays
     *   disabled and is marked pending; a later status refresh that confirms
     *   the account activates it.
     * - A deliberate user disable is respected by every background refresh
     *   (webhook, refresh command, storefront status check). Only a user
     *   action lifts it: an explicit enable, or completing OAuth again for
     *   this currency (connecting = true).
     * - Activation follows StripeConnectAccountResolver::activationReadiness():
     *   a chargeable account, or a verified TEST account Stripe has not
     *   enabled for charges yet, is activated; anything else (unverified
     *   status, LIVE account that cannot charge) waits as awaiting_account.
     *   Payments still need a chargeable account; there is no platform
     *   fallback.
     *
     * Only this currency's records change.
     *
     * @return string activated|awaiting_account|disabled_by_user|unchanged|not_connected
     */
    public function syncActivation(int $storeId, string $currency, ?array $accountStatus, bool $connecting): string
    {
        $currency = strtoupper(trim($currency));

        return DB::connection('tenant')->transaction(function () use ($storeId, $currency, $accountStatus, $connecting) {
            $connection = StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->lockForUpdate()->first();
            $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->lockForUpdate()->first();
            if (!$connection || !$connection->is_connected || !$method) {
                return 'not_connected';
            }

            $stored = $method->configuration ?? [];
            $lifecycle = is_array($stored['stripeLifecycle'][$currency] ?? null) ? $stored['stripeLifecycle'][$currency] : [];
            if (!$connecting && empty($lifecycle['activationPending'])) {
                return 'unchanged';
            }

            $currencySettings = is_array($stored['currencySettings'] ?? null) ? $stored['currencySettings'] : [];
            $entry = is_array($currencySettings[$currency] ?? null) ? $currencySettings[$currency] : [];
            $outcome = 'activated';

            if (!empty($lifecycle['disabledByUser']) && $connecting) {
                // Completing OAuth for this currency is itself a deliberate
                // user action (like Enable): it lifts a previous disable.
                // Background refreshes never get here (connecting = false).
                unset($stored['stripeLifecycle'][$currency]);
                $lifecycle = [];
            }

            if (!empty($lifecycle['disabledByUser'])) {
                $outcome = 'disabled_by_user';
                $connection->is_enabled = false;
            } elseif (!StripeConnectAccountResolver::activationReadiness(
                $accountStatus,
                $connection->livemode === null ? null : (bool) $connection->livemode,
                $currency
            )['ready']) {
                $outcome = 'awaiting_account';
                // The connection's own flags keep it unavailable; the stored
                // currencySettings are left as they are.
                $stored['stripeLifecycle'][$currency] = ['activationPending' => true];
                $connection->is_enabled = false;
                $connection->is_configured = false;
            } else {
                // Keep the merchant's saved settings for this currency; fall
                // back to the connection's settings, then to card only.
                $settings = $this->settingsFromLegacy($entry, null, $storeId, $currency)
                    ?: array_diff_key($connection->configuration ?? [], array_flip(['isEnabled', 'isConfigured', 'available_countries']));
                $options = is_array($settings['payment_methods'] ?? null) ? $settings['payment_methods'] : [];
                if (!in_array(true, array_map('boolval', $options), true)) {
                    $settings['payment_methods'] = array_merge($options, ['card' => true]);
                }
                $countries = $entry['available_countries'] ?? $connection->available_countries ?? $method->available_countries;

                $currencySettings[$currency] = array_merge(
                    $settings,
                    $countries !== null ? ['available_countries' => $countries] : [],
                    ['isEnabled' => true, 'isConfigured' => true]
                );
                unset($stored['stripeLifecycle'][$currency]);
                $connection->configuration = $settings;
                $connection->available_countries = $countries;
                $connection->is_enabled = true;
                $connection->is_configured = true;
            }

            if ($outcome !== 'disabled_by_user') {
                // Only a record already using per-currency settings gets an
                // entry; a legacy store-wide record is not converted (that
                // would change how its other currencies resolve).
                if ($outcome === 'activated' && array_key_exists('currencySettings', $stored)) {
                    $stored['currencySettings'] = $currencySettings;
                }
                $method->configuration = $stored;
                $method->save();
            }
            $connection->save();

            Log::info('Stripe currency activation evaluated.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'outcome' => $outcome,
                'trigger' => $connecting ? 'connect' : 'status_refresh',
            ]);

            return $outcome;
        });
    }

    /**
     * Delete a store currency's Stripe connection: the tenant
     * store_stripe_currency_connections row (credentials, settings, status)
     * and the central stripe_currency_accounts record, and mark the
     * currency's Stripe settings disabled and unconfigured so no mode keeps
     * offering Stripe for it. Idempotent: a retry finishes a partial removal.
     * Payments keep their own account snapshot; webhook history is untouched.
     */
    private function removeConnection(int $storeId, string $currency, ?string $accountId): void
    {
        DB::connection('tenant')->transaction(function () use ($storeId, $currency) {
            StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->delete();

            $method = StorePaymentMethod::forStore($storeId)
                ->where('method_code', 'stripe')
                ->lockForUpdate()
                ->first();
            if ($method) {
                $configuration = $method->configuration ?? [];
                $settings = $configuration['currencySettings'] ?? [];
                $settings = is_array($settings) ? $settings : [];
                $settings[$currency] = ['isEnabled' => false, 'isConfigured' => false];
                $configuration['currencySettings'] = $settings;
                // No connection left to activate; a user disable mark stays.
                if (empty($configuration['stripeLifecycle'][$currency]['disabledByUser'])) {
                    unset($configuration['stripeLifecycle'][$currency]);
                }
                $method->configuration = $configuration;
                $method->save();
            }
        });

        $centralStore = $this->resolver->centralStoreForTenantId($storeId);
        if (!$centralStore) {
            return;
        }

        DB::connection('central')->table('stripe_currency_accounts')
            ->where('store_id', $storeId)
            ->where('currency', $currency)
            ->delete();

        if ($accountId !== null
            && hash_equals((string) ($centralStore->stripe_account_id ?? ''), $accountId)) {
            DB::connection('central')->table('stores')
                ->where('legacy_store_id', $storeId)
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
     * With $livemode only the connections of that environment: a standard
     * account has the same acct_ ID in test and live mode, and a test-mode
     * event must never change the live connection (or the reverse).
     */
    public function recordAccountStatus(int $storeId, string $accountId, array $status, ?bool $livemode = null): int
    {
        $updated = 0;
        StoreStripeCurrencyConnection::forStore($storeId)
            ->where('stripe_account_id', $accountId)
            ->where('is_connected', true)
            ->when($livemode !== null, fn ($query) => $query->where('livemode', $livemode))
            ->get()
            ->each(function (StoreStripeCurrencyConnection $connection) use ($status, &$updated, $storeId) {
                $previous = $connection->account_status ?? [];
                // CountrySpec currencies are only re-read on reconnect; keep
                // them while the account's country is unchanged.
                if (($status['supportedCurrencies'] ?? null) === null
                    && ($previous['country'] ?? null) === ($status['country'] ?? null)) {
                    $status['supportedCurrencies'] = $previous['supportedCurrencies'] ?? null;
                }
                // account.updated carries no wallet/domain data: keep the
                // last wallet eligibility check (StripeWalletEligibilityService).
                if (!array_key_exists('wallets', $status) && isset($previous['wallets'])) {
                    $status['wallets'] = $previous['wallets'];
                }
                $connection->account_status = $status;
                $connection->save();
                $updated++;
                // A currency waiting for the account to become chargeable.
                $this->syncActivation($storeId, (string) $connection->currency, $status, false);
            });

        return $updated;
    }

    /**
     * The merchant revoked the platform's access in Stripe
     * (account.application.deauthorized). Access is already gone, so the
     * local connection is removed without calling Stripe. Historical payment
     * snapshots are not touched.
     */
    public function markRevoked(int $storeId, string $accountId): int
    {
        $currencies = StoreStripeCurrencyConnection::forStore($storeId)
            ->where('stripe_account_id', $accountId)
            ->pluck('currency');

        foreach ($currencies as $currency) {
            $this->removeConnection($storeId, strtoupper((string) $currency), $accountId);
        }

        // Pre-registry stores kept the account on the stripe payment method.
        $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
        if ($method && hash_equals((string) (($method->credentials ?? [])['stripe_user_id'] ?? ''), $accountId)) {
            app(PaymentSettingsService::class)->disconnectStripeAccount($storeId);
        }

        $centralStore = $this->resolver->centralStoreForTenantId($storeId);
        if ($centralStore) {
            DB::connection('central')->table('stripe_currency_accounts')
                ->where('store_id', $storeId)
                ->where('stripe_account_id', $accountId)
                ->delete();

            if (hash_equals((string) ($centralStore->stripe_account_id ?? ''), $accountId)) {
                DB::connection('central')->table('stores')
                    ->where('legacy_store_id', $storeId)
                    ->update([
                        'stripe_account_id' => null,
                        'stripe_livemode' => null,
                        'stripe_connected_at' => null,
                        'updated_at' => now(),
                    ]);
            }
        }

        return $currencies->count();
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
            $settings['currencySettings'],
            $settings['stripeLifecycle']
        );

        return $settings;
    }
}
