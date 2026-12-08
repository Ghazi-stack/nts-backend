<?php

namespace App\Services;

use App\Jobs\RefreshStripeWalletEligibility;
use App\Models\StoreStripeCurrencyConnection;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;
use Throwable;

/**
 * Keeps the Stripe eligibility of every storefront payment option current
 * (card, Apple Pay, Google Pay, Link, and through the account Adaptive
 * Pricing) without a manual "refresh status" call. Despite its name it is
 * not limited to wallets.
 *
 * The eligibility of a currency connection is recorded in three parts with
 * their own freshness, because the options depend on different Stripe data:
 *  - account: the connected account's capabilities (charges, card_payments,
 *    link_payments, supported currencies). Card, Link and Adaptive Pricing
 *    depend on it; account.updated webhooks keep it current as well.
 *  - domain: the storefront's payment method domain on the connected account
 *    (account_status.wallets: domainId, domainEnabled, applePay, googlePay,
 *    link statuses). Apple Pay and Google Pay need it active; Link is
 *    withheld when Stripe reports it inactive there. Card never needs it.
 *  - configuration: the Payment Method Configuration the checkout uses, if
 *    any (account_status.wallets.paymentMethodConfiguration: card, link,
 *    applePay, googlePay availability).
 *
 * Every read of the Stripe settings (storefront payment methods,
 * place-order, Checkout Session) asks staleParts(). A part is checked again
 * when it is missing, was made for another storefront domain, account or
 * Payment Method Configuration, failed, or is older than its lifetime
 * (ACTIVE_TTL_MINUTES when everything it covers is active, otherwise
 * INACTIVE_TTL_MINUTES so a change made in Stripe shows up within minutes).
 * Merchant triggers check every part, every time: the Stripe configuration
 * API (GET and PUT stripe/configuration), an account connected or
 * reconnected, the storefront URL changed, and Stripe's account.updated and
 * capability.updated events. They are never throttled away: a trigger that
 * arrives while a check of the same connection is running queues one more
 * full check, run as soon as the running one ends (PENDING_SECONDS), so a
 * change made in Stripe during a check is still read.
 *
 * The check runs after the response is sent (RefreshStripeWalletEligibility)
 * and under a lock per store, currency, account, environment and domain.
 * Storefront reads only schedule stale parts, at most once every
 * THROTTLE_SECONDS: shoppers never wait for Stripe and Stripe is not asked
 * repeatedly. Only read-only calls are made, on the currency's own
 * connected account with the key of its own environment. A part Stripe
 * could not read keeps its last verified result and is recorded in
 * refreshFailures, which makes it stale, so the next read retries it; an
 * option is never marked available from a failed or missing check.
 * Registering a domain stays an explicit merchant action
 * (POST stripe/connect/wallet-domain).
 */
class StripeWalletEligibilityRefresher
{
    public const PART_ACCOUNT = 'account';
    public const PART_DOMAIN = 'domain';
    public const PART_CONFIGURATION = 'configuration';
    public const PARTS = [self::PART_ACCOUNT, self::PART_DOMAIN, self::PART_CONFIGURATION];

    /** Lifetime of a part in which everything the store uses is active. */
    public const ACTIVE_TTL_MINUTES = 360;

    /** Lifetime of a part in which something the store uses is not active yet. */
    public const INACTIVE_TTL_MINUTES = 15;

    /**
     * A domain or configuration result older than this is no longer used,
     * even when Stripe keeps failing (StripeWalletEligibilityService).
     */
    public const MAX_AGE_DAYS = 7;

    /** Storefront reads schedule at most one stale-part check per connection and domain in this period. */
    public const THROTTLE_SECONDS = 300;

    /** How long a merchant trigger that found a check running waits to be run. */
    public const PENDING_SECONDS = 300;

    /** Checks one refresh() call runs at most: the first and the queued re-runs. */
    public const MAX_RUNS = 3;

    /**
     * The options a store's settings switch on, which decide what must be
     * checked. Card is always checked (it is the account's base method).
     *
     * @return array{card: bool, applePay: bool, googlePay: bool, link: bool}
     */
    public static function wantedOptions(array $configuration): array
    {
        $methods = is_array($configuration['payment_methods'] ?? null) ? $configuration['payment_methods'] : [];

        return [
            'card' => true,
            'applePay' => (bool) ($methods['apple_pay'] ?? false),
            'googlePay' => (bool) ($methods['google_pay'] ?? false),
            'link' => (bool) ($configuration['stripe_link_enabled'] ?? false) && (bool) ($methods['link'] ?? false),
        ];
    }

    /**
     * Which parts of the recorded eligibility can no longer be trusted.
     *
     * @param  array{card?: bool, applePay?: bool, googlePay?: bool, link?: bool}  $wanted
     * @return array<int, string> stale parts (PART_*)
     */
    public static function staleParts(?array $accountStatus, ?string $storefrontDomain, ?string $paymentMethodConfigurationId, array $wanted): array
    {
        $stale = [];
        // A part whose last check failed is retried on the next read.
        $failures = is_array($accountStatus['refreshFailures'] ?? null) ? $accountStatus['refreshFailures'] : [];
        if (self::accountIsStale($accountStatus, $wanted) || isset($failures[self::PART_ACCOUNT])) {
            $stale[] = self::PART_ACCOUNT;
        }
        $wallets = is_array($accountStatus['wallets'] ?? null) ? $accountStatus['wallets'] : null;

        $domainOptions = array_keys(array_filter([
            'applePay' => $wanted['applePay'] ?? false,
            'googlePay' => $wanted['googlePay'] ?? false,
            'link' => $wanted['link'] ?? false,
        ]));
        // Only when an option that uses the domain is switched on and the
        // store has a storefront URL to check.
        if ($storefrontDomain !== null && $domainOptions !== []
            && (self::domainIsStale($accountStatus, $wallets, $storefrontDomain, $domainOptions) || isset($failures[self::PART_DOMAIN]))) {
            $stale[] = self::PART_DOMAIN;
        }

        if ($paymentMethodConfigurationId !== null
            && (self::configurationIsStale($wallets, $paymentMethodConfigurationId, array_keys(array_filter($wanted))) || isset($failures[self::PART_CONFIGURATION]))) {
            $stale[] = self::PART_CONFIGURATION;
        }

        return $stale;
    }

    /** Whether any part needs a check (every option counted as switched on by default). */
    public static function needsRefresh(?array $accountStatus, ?string $storefrontDomain, ?string $paymentMethodConfigurationId, ?array $wanted = null): bool
    {
        $wanted ??= ['card' => true, 'applePay' => true, 'googlePay' => true, 'link' => true];

        return self::staleParts($accountStatus, $storefrontDomain, $paymentMethodConfigurationId, $wanted) !== [];
    }

    /**
     * Schedule a background check of the stale parts. Returns true when one
     * was scheduled.
     *
     * @param array{stripeAccountId?: ?string, environment?: ?string, accountStatus?: ?array} $connection
     */
    public function scheduleIfNeeded(int $storeId, string $currency, array $connection, ?string $storefrontDomain, ?string $paymentMethodConfigurationId, array $wanted): bool
    {
        if (self::staleParts($connection['accountStatus'] ?? null, $storefrontDomain, $paymentMethodConfigurationId, $wanted) === []) {
            return false;
        }

        return $this->schedule($storeId, $currency, $connection);
    }

    /**
     * Schedule a background check of one currency connection. A merchant
     * trigger checks every part and is never throttled (a check already
     * running for the connection queues one more full check instead, see
     * refresh()); a storefront read checks only the parts still stale when
     * it runs, at most once every THROTTLE_SECONDS.
     */
    public function schedule(int $storeId, string $currency, array $connection, bool $merchantChange = false): bool
    {
        $accountId = (string) ($connection['stripeAccountId'] ?? '');
        $environment = (string) ($connection['environment'] ?? '');
        if ($accountId === '' || !in_array($environment, ['sandbox', 'live'], true)) {
            return false;
        }
        $currency = strtoupper($currency);
        $domain = StripeWalletEligibilityService::storefrontDomain($storeId);

        if (!$merchantChange
            && !Cache::add('stripe_eligibility_scheduled:' . self::scope($storeId, $currency, $accountId, $environment, $domain), true, self::THROTTLE_SECONDS)) {
            return false;
        }

        RefreshStripeWalletEligibility::dispatch($storeId, $currency, $accountId, $environment, !$merchantChange)->afterResponse();

        return true;
    }

    /**
     * The settings that decide what is read from Stripe: the options switched
     * on (domain part) and the Payment Method Configuration (configuration
     * part). Adaptive Pricing and the transaction type are decided from the
     * settings and the account part alone, so they are not listed.
     */
    public static function eligibilityInputs(array $configuration): array
    {
        return [
            'options' => self::wantedOptions($configuration),
            'paymentMethodConfigurationId' => StripePaymentSettingsResolver::paymentMethodConfigurationId(
                $configuration['payment_method_configuration_id'] ?? null
            ),
        ];
    }

    /**
     * After a currency's Stripe settings were saved (and committed): every
     * part of that connection is checked again, whether or not a setting
     * changed, so a change the merchant made in Stripe shows up after any
     * save. The connection's own environment is used (testMode must match
     * it when saving). Runs after the response; never fails the save.
     */
    public function scheduleAfterSettingsSave(int $storeId, string $currency, StoreStripeCurrencyConnection $connection): bool
    {
        if (!$connection->is_connected || !$connection->stripe_account_id) {
            return false;
        }

        try {
            // Already checked with Stripe in this request, or checked
            // before its response (refreshForDashboard()): no second check.
            if (request()->attributes->get('stripeEligibilityCheckFollows')) {
                return false;
            }
            $scope = self::scope(
                $storeId,
                strtoupper($currency),
                (string) $connection->stripe_account_id,
                $connection->livemode ? 'live' : 'sandbox',
                StripeWalletEligibilityService::storefrontDomain($storeId)
            );
            if (isset(((array) request()->attributes->get('stripeEligibilityRefreshed', []))[$scope])) {
                return false;
            }

            return $this->schedule($storeId, $currency, [
                'stripeAccountId' => $connection->stripe_account_id,
                'environment' => $connection->livemode ? 'live' : 'sandbox',
            ], true);
        } catch (Throwable $exception) {
            Log::warning('Stripe eligibility check could not be scheduled after a settings save.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'exception_type' => get_class($exception),
            ]);

            return false;
        }
    }

    /**
     * GET stripe/configuration: a full check of the currency's connection
     * every time the merchant opens it, after the response (the response
     * shows the last verified result; the next one shows the new result).
     * Platform mode and legacy store-wide accounts have no currency
     * connection to record, so nothing is scheduled. Never fails the caller.
     */
    public function scheduleForDashboard(int $storeId, ?string $currency, ?array $connection): bool
    {
        if ($currency === null || !is_array($connection) || !empty($connection['legacy'])
            || empty($connection['isConnected'])) {
            return false;
        }

        try {
            return $this->schedule($storeId, $currency, $connection, true);
        } catch (Throwable $exception) {
            Log::warning('Stripe eligibility check could not be scheduled for the dashboard.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'exception_type' => get_class($exception),
            ]);

            return false;
        }
    }

    /**
     * The current request checks the saved connection itself before its
     * response (PUT stripe/configuration): a save in it schedules no check
     * after the response.
     */
    public static function checkFollowsInThisRequest(): void
    {
        request()->attributes->set('stripeEligibilityCheckFollows', true);
    }

    /**
     * Dashboard actions that decide on the result (GET and PUT
     * stripe/configuration, wallet provider listing, enable and disable): a full check of the currency's connection now,
     * before the response, so they use the current account and domain
     * status rather than the last scheduled one. Once per connection per
     * request (several services may ask). Read-only against Stripe; a part
     * Stripe could not read keeps its last verified result (refresh()).
     * Merchant settings are never changed. Platform mode and legacy
     * store-wide accounts have no currency connection to record. Never
     * fails the caller.
     *
     * @return bool whether a check ran in this call
     */
    public function refreshForDashboard(int $storeId, ?string $currency, ?array $connection): bool
    {
        if ($currency === null || !is_array($connection) || !empty($connection['legacy'])
            || empty($connection['isConnected'])) {
            return false;
        }
        $accountId = (string) ($connection['stripeAccountId'] ?? '');
        $environment = (string) ($connection['environment'] ?? '');
        if ($accountId === '' || !in_array($environment, ['sandbox', 'live'], true)) {
            return false;
        }

        try {
            $currency = strtoupper($currency);
            $scope = self::scope($storeId, $currency, $accountId, $environment, StripeWalletEligibilityService::storefrontDomain($storeId));
            $attributes = request()->attributes;
            $done = (array) $attributes->get('stripeEligibilityRefreshed', []);
            if (isset($done[$scope])) {
                return false;
            }
            $done[$scope] = true;
            $attributes->set('stripeEligibilityRefreshed', $done);

            $this->refresh($storeId, $currency, $accountId, $environment, false);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Stripe eligibility could not be refreshed for the dashboard.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'exception_type' => get_class($exception),
            ]);

            return false;
        }
    }

    /**
     * Schedule a full check of every connected Stripe currency of a store
     * (optionally one account and environment): its storefront URL changed,
     * or Stripe reported an account change. Never fails the caller.
     */
    public function scheduleForStore(int $storeId, ?string $accountId = null, ?bool $livemode = null): int
    {
        $scheduled = 0;
        try {
            StoreStripeCurrencyConnection::forStore($storeId)
                ->where('is_connected', true)
                ->whereNotNull('stripe_account_id')
                ->when($accountId !== null, fn ($query) => $query->where('stripe_account_id', $accountId))
                ->when($livemode !== null, fn ($query) => $query->where('livemode', $livemode))
                ->get()
                ->each(function (StoreStripeCurrencyConnection $connection) use ($storeId, &$scheduled) {
                    $scheduled += (int) $this->schedule($storeId, (string) $connection->currency, [
                        'stripeAccountId' => $connection->stripe_account_id,
                        'environment' => $connection->livemode ? 'live' : 'sandbox',
                    ], true);
                });
        } catch (Throwable $exception) {
            Log::warning('Stripe eligibility checks could not be scheduled.', [
                'store_id' => $storeId,
                'exception_type' => get_class($exception),
                'message' => $exception->getMessage(),
                'exception' => $exception,
                'sql_state' => $exception instanceof \Illuminate\Database\QueryException
                    ? ($exception->errorInfo[0] ?? null)
                    : null,
                'error_code' => $exception instanceof \Illuminate\Database\QueryException
                    ? ($exception->errorInfo[1] ?? null)
                    : null,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
        }

        return $scheduled;
    }

    /**
     * Read the eligibility from Stripe for the connection that is current for
     * this store and currency, and record it. Read-only against Stripe.
     *
     * One check per connection and domain at a time (a lock). A full check
     * (merchant trigger) that finds another one running is not dropped: it
     * is queued (PENDING_SECONDS) and the running caller runs one more full
     * check once it ends, so what changed in Stripe meanwhile is read. A
     * stale-only check (storefront read) that finds one running is skipped:
     * the running check covers it. Null when skipped or queued, the
     * connection changed since it was scheduled, or the environment's key is
     * missing.
     *
     * @return array|null the recorded account status
     */
    public function refresh(int $storeId, string $currency, string $accountId, string $environment, bool $onlyIfStale = false): ?array
    {
        $currency = strtoupper($currency);
        $domain = StripeWalletEligibilityService::storefrontDomain($storeId);
        $scope = self::scope($storeId, $currency, $accountId, $environment, $domain);
        $lock = Cache::lock('stripe_eligibility_refresh:' . $scope, 60);
        $pendingKey = 'stripe_eligibility_pending:' . $scope;
        $result = null;

        for ($run = 0; $run < self::MAX_RUNS; $run++) {
            if (!$lock->get()) {
                if (!$onlyIfStale) {
                    Cache::put($pendingKey, true, self::PENDING_SECONDS);
                }

                return $result;
            }
            try {
                // Triggers from now on are covered only by a later run.
                Cache::forget($pendingKey);
                $result = $this->refreshLocked($storeId, $currency, $accountId, $environment, $domain, $onlyIfStale);
            } finally {
                $lock->release();
            }
            if (!Cache::get($pendingKey)) {
                return $result;
            }
            // A full check was asked for while this one ran.
            $onlyIfStale = false;
        }

        return $result;
    }

    private function refreshLocked(int $storeId, string $currency, string $accountId, string $environment, ?string $domain, bool $onlyIfStale): ?array
    {
        try {
            $livemode = $environment === 'live';
            $record = StoreStripeCurrencyConnection::forStore($storeId)
                ->forCurrency($currency)
                ->where('stripe_account_id', $accountId)
                ->where('livemode', $livemode)
                ->where('is_connected', true)
                ->first();
            if (!$record) {
                // Disconnected, replaced or another environment: nothing to record.
                return null;
            }

            // The environment's own platform key: a sandbox account is never
            // read with the live key or the other way round.
            $secret = config("services.stripe.connect.{$environment}.secret");
            if (!StripePlatformKeys::secretMatches($secret, $livemode)) {
                return null;
            }

            $configurationId = StripeWalletEligibilityService::paymentMethodConfigurationFor($storeId, $currency);
            $previous = is_array($record->account_status) ? $record->account_status : null;
            $wanted = self::wantedOptions(is_array($record->configuration) ? $record->configuration : []);
            $parts = $onlyIfStale
                ? self::staleParts($previous, $domain, $configurationId, $wanted)
                : self::PARTS;
            if ($parts === []) {
                // Another check already brought it up to date.
                return $previous;
            }

            $status = $previous ?? [];
            $checked = [];
            $failed = [];

            if (in_array(self::PART_ACCOUNT, $parts, true)) {
                try {
                    $account = app(StripeAccountStatusService::class)->fetch($accountId, $environment);
                    // CountrySpec currencies are kept while the country is unchanged.
                    if (($account['supportedCurrencies'] ?? null) === null
                        && ($status['country'] ?? null) === ($account['country'] ?? null)) {
                        $account['supportedCurrencies'] = $status['supportedCurrencies'] ?? null;
                    }
                    // The domain/configuration snapshot is not part of the account.
                    $status = array_replace($status, $account);
                    $checked[] = self::PART_ACCOUNT;
                } catch (Throwable $exception) {
                    $failed[self::PART_ACCOUNT] = get_class($exception);
                }
            }

            $checkDomain = in_array(self::PART_DOMAIN, $parts, true) && $domain !== null;
            $checkConfiguration = in_array(self::PART_CONFIGURATION, $parts, true) && $configurationId !== null;
            if ($checkDomain || $checkConfiguration) {
                $fresh = app(StripeWalletEligibilityService::class)->fetch(
                    new StripeClient($secret),
                    $accountId,
                    $checkDomain ? $domain : null,
                    $checkConfiguration ? $configurationId : null
                );
                $wallets = is_array($status['wallets'] ?? null) ? $status['wallets'] : null;

                if ($checkDomain) {
                    if (!empty($fresh['domainError']) && $wallets !== null) {
                        // Keep the last verified domain result.
                        $failed[self::PART_DOMAIN] = (string) $fresh['domainError'];
                    } else {
                        $wallets = array_replace($wallets ?? [], array_intersect_key($fresh, array_flip(StripeWalletEligibilityService::DOMAIN_FIELDS)));
                        if (empty($fresh['domainError'])) {
                            unset($wallets['domainError']);
                            $checked[] = self::PART_DOMAIN;
                        } else {
                            $wallets['domainError'] = $fresh['domainError'];
                            $failed[self::PART_DOMAIN] = (string) $fresh['domainError'];
                        }
                    }
                }

                if ($checkConfiguration) {
                    $configuration = $fresh['paymentMethodConfiguration'] ?? null;
                    $previousConfiguration = $wallets['paymentMethodConfiguration'] ?? null;
                    if (!empty($configuration['error'])
                        && is_array($previousConfiguration) && ($previousConfiguration['id'] ?? null) === $configurationId
                        && empty($previousConfiguration['error'])) {
                        // Keep the last verified configuration result.
                        $failed[self::PART_CONFIGURATION] = (string) $configuration['error'];
                    } else {
                        $wallets ??= [];
                        $wallets['paymentMethodConfiguration'] = is_array($configuration)
                            ? $configuration + ['verifiedAt' => now()->toIso8601String()]
                            : null;
                        if (empty($configuration['error'])) {
                            $checked[] = self::PART_CONFIGURATION;
                        } else {
                            $failed[self::PART_CONFIGURATION] = (string) $configuration['error'];
                        }
                    }
                }

                if ($wallets !== null) {
                    $status['wallets'] = $wallets;
                }
            }

            // Failed parts stay stale (retried on the next read) until a
            // check of that part succeeds. Without a verified result there
            // is nothing to protect: a missing status is stale anyway, and
            // stays missing (never a status made of failures only).
            $failures = is_array($status['refreshFailures'] ?? null) ? $status['refreshFailures'] : [];
            foreach ($checked as $part) {
                unset($failures[$part]);
            }
            foreach (empty($previous) ? [] : array_keys($failed) as $part) {
                $failures[$part] = now()->toIso8601String();
            }
            if ($failures === []) {
                unset($status['refreshFailures']);
            } else {
                $status['refreshFailures'] = $failures;
            }

            if ($status !== ($previous ?? [])) {
                $record->account_status = $status;
                $record->save();
                if (in_array(self::PART_ACCOUNT, $checked, true)) {
                    // A currency waiting for its account to become chargeable.
                    app(StripeCurrencyConnectionService::class)->syncActivation($storeId, $currency, $status, false);
                }
            }

            $context = [
                'store_id' => $storeId,
                'currency' => $currency,
                'stripe_account_id' => $accountId,
                'environment' => $environment,
                'domain' => $domain,
                'checked' => $checked,
                'failed' => $failed,
                'card_payments' => $status['cardPayments'] ?? null,
                'link_payments' => $status['linkPayments'] ?? null,
                'domain_registered' => !empty($status['wallets']['domainId']),
                'apple_pay_status' => $status['wallets']['applePay']['status'] ?? null,
                'google_pay_status' => $status['wallets']['googlePay']['status'] ?? null,
                'link_domain_status' => $status['wallets']['link']['status'] ?? null,
            ];
            if ($failed !== []) {
                Log::warning('Stripe payment eligibility could not be fully read; the last verified results are kept.', $context);
            } else {
                Log::info('Stripe payment eligibility refreshed.', $context);
            }

            return $status !== [] ? $status : null;
        } catch (Throwable $exception) {
            Log::warning('Stripe payment eligibility could not be refreshed.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'stripe_account_id' => $accountId,
                'environment' => $environment,
                'exception_type' => get_class($exception),
            ] + self::failureContext($exception));

            return null;
        }
    }

    /**
     * What went wrong, without credentials or data: for a database error
     * its SQLSTATE, driver code, database message (logins masked), the
     * connection and the statement with placeholders (never the bindings);
     * and the application file and line it came from.
     */
    private static function failureContext(Throwable $exception): array
    {
        $context = [];
        if ($exception instanceof \Illuminate\Database\QueryException) {
            $errorInfo = is_array($exception->errorInfo ?? null) ? $exception->errorInfo : [];
            $message = $errorInfo[2] ?? $exception->getPrevious()?->getMessage() ?? '';
            $context = [
                'db_connection' => $exception->getConnectionName(),
                'sqlstate' => $errorInfo[0] ?? null,
                'driver_code' => $errorInfo[1] ?? null,
                'db_message' => mb_substr((string) preg_replace("/'[^']*'@'[^']*'/", "'***'@'***'", (string) $message), 0, 300),
                'sql' => mb_substr($exception->getSql(), 0, 500),
            ];
        } else {
            $context['message'] = mb_substr($exception->getMessage(), 0, 300);
        }

        $root = base_path('app') . DIRECTORY_SEPARATOR;
        foreach (array_merge([['file' => $exception->getFile(), 'line' => $exception->getLine()]], $exception->getTrace()) as $frame) {
            $file = (string) ($frame['file'] ?? '');
            if (str_starts_with($file, $root)) {
                $context['origin'] = 'app/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($root))) . ':' . ($frame['line'] ?? '?');
                break;
            }
        }

        return $context;
    }

    private static function accountIsStale(?array $accountStatus, array $wanted): bool
    {
        if (!is_array($accountStatus)) {
            return true;
        }
        $healthy = !empty($accountStatus['chargesEnabled'])
            && in_array($accountStatus['cardPayments'] ?? null, [null, 'active'], true)
            && (empty($wanted['link']) || ($accountStatus['linkPayments'] ?? null) === 'active');

        return self::olderThan($accountStatus['verifiedAt'] ?? null, $healthy);
    }

    private static function domainIsStale(?array $accountStatus, ?array $wallets, string $storefrontDomain, array $domainOptions): bool
    {
        if ($wallets === null || empty($wallets['domainChecked'])
            || ($wallets['domain'] ?? null) !== $storefrontDomain
            || !empty($wallets['domainError'])) {
            return true;
        }
        if (isset($accountStatus['accountId']) && ($wallets['accountId'] ?? null) !== $accountStatus['accountId']) {
            // Checked on another account, or before the account was recorded.
            return true;
        }
        $allActive = !empty($wallets['domainId']) && !empty($wallets['domainEnabled']);
        foreach ($domainOptions as $option) {
            $allActive = $allActive && ($wallets[$option]['status'] ?? null) === 'active';
        }

        return self::olderThan($wallets['verifiedAt'] ?? null, $allActive);
    }

    private static function configurationIsStale(?array $wallets, string $configurationId, array $wantedOptions): bool
    {
        $configuration = $wallets['paymentMethodConfiguration'] ?? null;
        if (!is_array($configuration) || ($configuration['id'] ?? null) !== $configurationId || !empty($configuration['error'])) {
            return true;
        }
        $allAvailable = true;
        foreach ($wantedOptions as $option) {
            $allAvailable = $allAvailable && ($configuration[$option] ?? null) === true;
        }

        return self::olderThan($configuration['verifiedAt'] ?? ($wallets['verifiedAt'] ?? null), $allAvailable);
    }

    private static function olderThan(mixed $verifiedAt, bool $healthy): bool
    {
        if (!is_string($verifiedAt) || $verifiedAt === '') {
            return true;
        }
        try {
            $at = Carbon::parse($verifiedAt);
        } catch (Throwable) {
            return true;
        }

        return $at->lt(now()->subMinutes($healthy ? self::ACTIVE_TTL_MINUTES : self::INACTIVE_TTL_MINUTES));
    }

    /** Store, currency, account, environment and domain of one check. */
    private static function scope(int $storeId, string $currency, string $accountId, string $environment, ?string $domain): string
    {
        return $storeId . ':' . $currency . ':' . hash('sha256', $accountId . '|' . $environment . '|' . ($domain ?? ''));
    }
}
