<?php

namespace App\Console\Commands;

use App\Models\StorePaymentMethod;
use App\Services\PaymentSettingsService;
use App\Services\StoreIdentity;
use App\Services\StripeConnectAccountResolver;
use App\Services\StripePaymentSettingsResolver;
use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only: explains why Stripe is or is not active for one store currency,
 * check by check, using the same resolvers as the dashboard and storefront.
 * Prints flags only - never account IDs, tokens or credentials. Writes
 * nothing.
 */
class DiagnoseStripeCurrency extends Command
{
    protected $signature = 'stripe:diagnose-currency
                            {--store-hash= : The store (store_hash)}
                            {--currency=USD : Currency code}
                            {--live : Also read the account from Stripe (read-only) and compare it with the stored snapshot}';

    protected $description = 'Read-only diagnosis of Stripe availability for one store currency';

    public function handle(TenantCredentialResolver $tenantResolver, StoreIdentity $identity): int
    {
        $currency = strtoupper(trim((string) $this->option('currency')));
        $store = $identity->storeForHash($this->option('store-hash'));
        if (!$store) {
            $this->error('No active store for that store hash.');

            return self::FAILURE;
        }

        $storeId = $identity->storeId($store);
        $report = [
            'mode' => [
                'connectEnabled' => StripeConnectAccountResolver::connectEnabled(),
                'dynamicSettingsEnabled' => (bool) config('services.stripe.connect.dynamic_settings_enabled', config('services.stripe.dynamic_settings_enabled', false)),
                'platformKeyConfigured' => is_string(config('services.stripe.key')) && config('services.stripe.key') !== '',
            ],
            'store' => ['storeId' => $storeId, 'hasStoreId' => $storeId !== null],
        ];

        if ($storeId === null) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->error('The store has no legacy_store_id, so it has no payment identity.');

            return self::FAILURE;
        }

        try {
            $tenantResolver->connectByStoreHash($store->store_hash);
            $tenant = DB::connection('tenant');

            $row = $tenant->table('store_stripe_currency_connections')
                ->where('store_id', $storeId)->where('currency', $currency)->first();
            $credentials = null;
            $credentialsReadable = null;
            if ($row && !empty($row->credentials)) {
                try {
                    $credentials = json_decode(decrypt($row->credentials, false), true);
                    $credentialsReadable = is_array($credentials);
                } catch (Throwable) {
                    $credentialsReadable = false;
                }
            }
            $report['tenantConnection'] = [
                'exists' => (bool) $row,
                'rowsForThisCurrencyUnderOtherStoreIds' => $tenant->table('store_stripe_currency_connections')
                    ->where('currency', $currency)->where('store_id', '!=', $storeId)->count(),
                'isConnected' => $row ? (bool) $row->is_connected : null,
                'isEnabled' => $row ? (bool) $row->is_enabled : null,
                'isConfigured' => $row ? (bool) $row->is_configured : null,
                'livemode' => $row ? ($row->livemode === null ? null : (bool) $row->livemode) : null,
                'hasAccountId' => $row ? !empty($row->stripe_account_id) : null,
                'credentialsReadable' => $credentialsReadable,
                'credentialsAccountMatchesRow' => is_array($credentials) && $row
                    ? hash_equals((string) $row->stripe_account_id, (string) ($credentials['stripe_user_id'] ?? ''))
                    : null,
                'credentialsHaveAccessToken' => is_array($credentials) ? !empty($credentials['access_token']) : null,
                'credentialsLivemodeMatchesRow' => is_array($credentials) && $row && array_key_exists('livemode', $credentials)
                    ? (bool) $credentials['livemode'] === (bool) $row->livemode
                    : null,
                'accountStatusRecorded' => $row ? !empty($row->account_status) : null,
            ];

            $statusService = app(\App\Services\StripeAccountStatusService::class);
            $stored = $row && !empty($row->account_status) ? json_decode($row->account_status, true) : null;
            $report['storedAccountStatus'] = is_array($stored) ? $this->statusSummary($stored, $statusService, $currency) : null;

            if ($this->option('live') && $row && !empty($row->stripe_account_id) && $row->livemode !== null) {
                // Same call as stripe:refresh-account-status; nothing is saved.
                $environment = $row->livemode ? 'live' : 'sandbox';
                try {
                    $live = $statusService->fetch((string) $row->stripe_account_id, $environment);
                    $report['liveAccountStatus'] = ['environmentQueried' => $environment]
                        + $this->statusSummary($live, $statusService, $currency);
                    $report['storedSnapshotStale'] = is_array($stored)
                        && (($stored['chargesEnabled'] ?? null) !== $live['chargesEnabled']
                            || ($stored['cardPayments'] ?? null) !== $live['cardPayments']);
                } catch (Throwable $e) {
                    $report['liveAccountStatus'] = ['environmentQueried' => $environment, 'error' => get_class($e), 'message' => $e->getMessage()];
                }
            }

            $central = DB::connection('central')->table('stripe_currency_accounts')
                ->where('store_id', $storeId)->where('currency', $currency)->get();
            $active = $central->firstWhere('is_active', true);
            $report['centralAccount'] = [
                'rows' => $central->count(),
                'activeRows' => $central->where('is_active', true)->count(),
                'activeMatchesTenantAccount' => $active && $row
                    ? hash_equals((string) $active->stripe_account_id, (string) $row->stripe_account_id)
                    : null,
                'activeLivemodeMatchesTenant' => $active && $row
                    ? (bool) $active->livemode === (bool) $row->livemode
                    : null,
                'rowsKeyedByRegistryPrimaryKey' => (int) $store->id !== $storeId
                    ? DB::connection('central')->table('stripe_currency_accounts')
                        ->where('store_id', $store->id)->where('currency', $currency)->count()
                    : 0,
            ];

            $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
            $entry = $method ? (($method->configuration ?? [])['currencySettings'][$currency] ?? null) : null;
            $report['stripeMethod'] = [
                'exists' => (bool) $method,
                'parentIsEnabled' => $method ? (bool) $method->is_enabled : null,
                'parentIsConfigured' => $method ? (bool) $method->is_configured : null,
                'hasCurrencySettings' => $method ? array_key_exists('currencySettings', $method->configuration ?? []) : null,
                'currencyEntryExists' => is_array($entry),
                'currencyEntryIsEnabled' => is_array($entry) ? (bool) ($entry['isEnabled'] ?? false) : null,
                'currencyEntryIsConfigured' => is_array($entry) ? (bool) ($entry['isConfigured'] ?? false) : null,
                'availableCurrencies' => $method?->available_currencies,
            ];

            $currencyRow = $tenant->table('currencies')->where('store_id', $storeId)->where('code', $currency)->first();
            $report['currency'] = $currencyRow ? [
                'enabled' => (bool) $currencyRow->enabled,
                'isDefault' => (bool) $currencyRow->is_default,
                'isTransactional' => (bool) $currencyRow->is_transactional,
            ] : ['exists' => false];

            $effective = $method ? app(PaymentSettingsService::class)->getEffectiveSettings($method, $currency) : null;
            $resolved = app(StripePaymentSettingsResolver::class)->resolve($storeId, $currency);
            $report['result'] = [
                'isEnabled' => $effective['isEnabled'] ?? false,
                'isConfigured' => $effective['isConfigured'] ?? false,
                'resolvedActive' => (bool) ($resolved['active'] ?? false),
                'resolvedReason' => $resolved['reason'] ?? null,
            ];
        } catch (Throwable $e) {
            $report['error'] = get_class($e);
        } finally {
            try {
                $tenantResolver->disconnect();
            } catch (Throwable) {
            }
        }

        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return isset($report['error']) ? self::FAILURE : self::SUCCESS;
    }

    /** Capability fields of a status snapshot plus how the resolver judges it (no account ID). */
    private function statusSummary(array $status, \App\Services\StripeAccountStatusService $service, string $currency): array
    {
        $evaluation = $service->evaluate($status, $currency);

        return [
            'accountType' => $status['type'] ?? null,
            'country' => $status['country'] ?? null,
            'chargesEnabled' => $status['chargesEnabled'] ?? null,
            'payoutsEnabled' => $status['payoutsEnabled'] ?? null,
            'detailsSubmitted' => $status['detailsSubmitted'] ?? null,
            'cardPayments' => $status['cardPayments'] ?? null,
            'currencySupported' => is_array($status['supportedCurrencies'] ?? null)
                ? in_array($currency, $status['supportedCurrencies'], true)
                : null,
            'requirements' => $status['requirements'] ?? 'not recorded (snapshot predates requirement tracking)',
            'verifiedAt' => $status['verifiedAt'] ?? null,
            'evaluation' => $evaluation['available'] ? 'available' : $evaluation['reason'],
        ];
    }
}
