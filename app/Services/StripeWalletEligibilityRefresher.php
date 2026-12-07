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
 * Keeps the Apple Pay / Google Pay eligibility snapshot
 * (account_status.wallets of a currency connection) current without a
 * manual "refresh status" call.
 *
 * Every read of the Stripe settings (storefront payment methods,
 * place-order, Checkout Session) asks needsRefresh(). The snapshot is
 * checked again when it is missing, was made for another storefront
 * domain, Stripe account or Payment Method Configuration, failed, or is
 * older than its lifetime (shorter while a wallet is not active, so a
 * domain verified in Stripe shows up within minutes). The check runs after
 * the response is sent (RefreshStripeWalletEligibility), at most once per
 * store, currency, account and environment every THROTTLE_SECONDS, and
 * under a lock, so shoppers never wait for Stripe and Stripe is not asked
 * repeatedly. Until it completes the latest known result is returned.
 *
 * Only read-only Stripe calls are made (payment method domains, Payment
 * Method Configuration, account). Registering a domain stays an explicit
 * merchant action (POST stripe/connect/wallet-domain).
 */
class StripeWalletEligibilityRefresher
{
    /** Lifetime of a snapshot in which every wallet is active. */
    public const ACTIVE_TTL_MINUTES = 360;

    /** Lifetime of a snapshot in which a wallet is not active yet. */
    public const INACTIVE_TTL_MINUTES = 15;

    /** At most one background check per connection in this period. */
    public const THROTTLE_SECONDS = 300;

    /** Repeated saves of the settings schedule at most one check in this period. */
    public const SETTINGS_THROTTLE_SECONDS = 30;

    /**
     * Whether the snapshot can no longer be trusted for this storefront
     * domain, account and Payment Method Configuration.
     */
    public static function needsRefresh(?array $accountStatus, ?string $storefrontDomain, ?string $paymentMethodConfigurationId): bool
    {
        if ($storefrontDomain === null) {
            // Nothing to check until the store has a storefront URL.
            return false;
        }
        if (!is_array($accountStatus) || empty($accountStatus['chargesEnabled'])) {
            // An account that cannot charge has no usable wallet; the
            // account status itself is refreshed by its own flows. A
            // missing status is read together with the wallets.
            return !is_array($accountStatus);
        }

        $wallets = $accountStatus['wallets'] ?? null;
        if (!is_array($wallets) || empty($wallets['domainChecked'])
            || ($wallets['domain'] ?? null) !== $storefrontDomain
            || !empty($wallets['domainError'])) {
            return true;
        }
        if (isset($accountStatus['accountId']) && ($wallets['accountId'] ?? null) !== $accountStatus['accountId']) {
            // Checked on another account, or before the account was recorded.
            return true;
        }
        $configuration = $wallets['paymentMethodConfiguration'] ?? null;
        if (($configuration['id'] ?? null) !== $paymentMethodConfigurationId
            || ($paymentMethodConfigurationId !== null && !empty($configuration['error']))) {
            return true;
        }

        try {
            $verifiedAt = Carbon::parse((string) ($wallets['verifiedAt'] ?? ''));
        } catch (Throwable) {
            return true;
        }
        $allActive = ($wallets['applePay']['status'] ?? null) === 'active'
            && ($wallets['googlePay']['status'] ?? null) === 'active';

        return $verifiedAt->lt(now()->subMinutes($allActive ? self::ACTIVE_TTL_MINUTES : self::INACTIVE_TTL_MINUTES));
    }

    /**
     * Schedule a background check when the snapshot is stale. Returns true
     * when one was scheduled.
     *
     * @param array{stripeAccountId?: ?string, environment?: ?string, accountStatus?: ?array} $connection
     */
    public function scheduleIfNeeded(int $storeId, string $currency, array $connection, ?string $storefrontDomain, ?string $paymentMethodConfigurationId): bool
    {
        if (!self::needsRefresh($connection['accountStatus'] ?? null, $storefrontDomain, $paymentMethodConfigurationId)) {
            return false;
        }

        return $this->schedule($storeId, $currency, $connection);
    }

    /**
     * Schedule a background check now. A merchant change (settings saved,
     * account connected) is throttled for SETTINGS_THROTTLE_SECONDS only,
     * so it is not swallowed by an earlier storefront-triggered check.
     */
    public function schedule(int $storeId, string $currency, array $connection, bool $merchantChange = false): bool
    {
        $accountId = (string) ($connection['stripeAccountId'] ?? '');
        $environment = (string) ($connection['environment'] ?? '');
        if ($accountId === '' || !in_array($environment, ['sandbox', 'live'], true)) {
            return false;
        }
        $currency = strtoupper($currency);

        $throttleKey = self::throttleKey($storeId, $currency, $accountId, $environment) . ($merchantChange ? ':merchant' : '');
        if (!Cache::add($throttleKey, true, $merchantChange ? self::SETTINGS_THROTTLE_SECONDS : self::THROTTLE_SECONDS)) {
            return false;
        }

        RefreshStripeWalletEligibility::dispatch($storeId, $currency, $accountId, $environment, !$merchantChange)->afterResponse();

        return true;
    }

    /**
     * Read the wallet eligibility from Stripe for the connection that is
     * current for this store and currency, and record it. Read-only against
     * Stripe. Skipped (null) when another check is running, the connection
     * changed since it was scheduled, or the environment's key is missing.
     */
    public function refresh(int $storeId, string $currency, string $accountId, string $environment, bool $onlyIfStale = false): ?array
    {
        $currency = strtoupper($currency);
        $lock = Cache::lock('stripe_wallet_refresh:' . $storeId . ':' . $currency . ':' . hash('sha256', $accountId . '|' . $environment), 60);
        if (!$lock->get()) {
            return null;
        }

        try {
            $livemode = $environment === 'live';
            $record = StoreStripeCurrencyConnection::forStore($storeId)
                ->forCurrency($currency)
                ->where('stripe_account_id', $accountId)
                ->where('livemode', $livemode)
                ->where('is_connected', true)
                ->first();
            if (!$record) {
                // Disconnected or replaced since: nothing to record.
                return null;
            }

            // The environment's own platform key: a sandbox account is never
            // read with the live key or the other way round.
            $secret = config("services.stripe.connect.{$environment}.secret");
            if (!StripePlatformKeys::secretMatches($secret, $livemode)) {
                return null;
            }

            $domain = StripeWalletEligibilityService::storefrontDomain($storeId);
            $configurationId = StripeWalletEligibilityService::paymentMethodConfigurationFor($storeId, $currency);
            $previous = is_array($record->account_status) ? $record->account_status : null;
            if ($onlyIfStale && !self::needsRefresh($previous, $domain, $configurationId)) {
                // Another check already brought it up to date.
                return $previous['wallets'] ?? null;
            }

            if ($previous === null) {
                // Never verified: read the account together with the wallets.
                $status = app(StripeAccountStatusService::class)->fetch($accountId, $environment, [
                    'storeId' => $storeId, 'currency' => $currency,
                ]);
            } else {
                $wallets = app(StripeWalletEligibilityService::class)->fetch(
                    new StripeClient($secret),
                    $accountId,
                    $domain,
                    $configurationId
                );
                if (isset($previous['wallets']) && (!empty($wallets['domainError'])
                    || ($configurationId !== null && !empty($wallets['paymentMethodConfiguration']['error'])))) {
                    // Stripe could not be read this time: keep the latest
                    // known result; the next check retries after the throttle.
                    Log::warning('Stripe wallet eligibility could not be read; the last result is kept.', [
                        'store_id' => $storeId,
                        'currency' => $currency,
                        'stripe_account_id' => $accountId,
                        'environment' => $environment,
                    ]);

                    return null;
                }
                $status = $previous;
                $status['wallets'] = $wallets;
            }

            $record->account_status = $status;
            $record->save();
            if ($previous === null) {
                app(StripeCurrencyConnectionService::class)->syncActivation($storeId, $currency, $status, false);
            }

            Log::info('Stripe wallet eligibility refreshed.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'stripe_account_id' => $accountId,
                'environment' => $environment,
                'domain' => $domain,
                'domain_registered' => !empty($status['wallets']['domainId']),
                'apple_pay_status' => $status['wallets']['applePay']['status'] ?? null,
                'google_pay_status' => $status['wallets']['googlePay']['status'] ?? null,
            ]);

            return $status['wallets'] ?? null;
        } catch (Throwable $exception) {
            Log::warning('Stripe wallet eligibility could not be refreshed.', [
                'store_id' => $storeId,
                'currency' => $currency,
                'stripe_account_id' => $accountId,
                'environment' => $environment,
                'exception_type' => get_class($exception),
            ]);

            return null;
        } finally {
            $lock->release();
        }
    }

    private static function throttleKey(int $storeId, string $currency, string $accountId, string $environment): string
    {
        return 'stripe_wallet_refresh_scheduled:' . $storeId . ':' . $currency . ':' . hash('sha256', $accountId . '|' . $environment);
    }
}
