<?php

namespace App\Services;

use Stripe\StripeClient;
use Throwable;

/**
 * Whether Apple Pay and Google Pay can really be used on a store's Stripe
 * account. Being switched on in the Stripe settings is not enough: Stripe
 * shows a wallet in the Payment Element only when
 *  - the account can take card payments (wallet payments are cards),
 *  - the storefront's domain is registered on the account that charges
 *    (the connected account for direct charges) and Stripe reports the
 *    wallet active on that domain, and
 *  - the Payment Method Configuration the checkout uses (if any) has the
 *    wallet available.
 *
 * The result is a snapshot kept under `wallets` in the connection's account
 * status. Storefront requests only read the snapshot; Stripe is called only
 * when the status is refreshed or the domain is registered by the merchant.
 */
class StripeWalletEligibilityService
{
    public const WALLETS = ['applePay' => 'apple_pay', 'googlePay' => 'google_pay'];

    /** Methods whose status Stripe reports on a payment method domain. */
    public const DOMAIN_METHODS = self::WALLETS + ['link' => 'link'];

    /** Methods whose availability is read from a Payment Method Configuration. */
    public const CONFIGURATION_METHODS = ['card' => 'card', 'link' => 'link'] + self::WALLETS;

    /** The domain part of the snapshot (StripeWalletEligibilityRefresher). */
    public const DOMAIN_FIELDS = [
        'domain', 'domainChecked', 'domainId', 'domainEnabled', 'applePay', 'googlePay', 'link',
        'accountId', 'verifiedAt', 'domainError',
    ];

    /**
     * Read the wallet eligibility of a connected account (read-only calls).
     *
     * @return array<string, mixed> the `wallets` snapshot
     */
    public function fetch(StripeClient $client, ?string $accountId, ?string $domain, ?string $paymentMethodConfigurationId): array
    {
        $options = $accountId ? ['stripe_account' => $accountId] : [];
        $snapshot = $this->emptySnapshot($domain);
        // The account the check was made on: a snapshot of another account
        // (reconnected or replaced) is never used for this one.
        $snapshot['accountId'] = $accountId;

        if ($domain !== null) {
            try {
                $domains = $client->paymentMethodDomains->all(['domain_name' => $domain, 'limit' => 1], $options);
                $record = $domains->data[0] ?? null;
                $snapshot['domainChecked'] = true;
                if ($record) {
                    $snapshot = $this->withDomain($snapshot, $record);
                }
            } catch (Throwable $e) {
                $snapshot['domainError'] = 'domain_lookup_failed';
            }
        }

        if ($paymentMethodConfigurationId !== null) {
            $snapshot['paymentMethodConfiguration'] = ['id' => $paymentMethodConfigurationId]
                + array_fill_keys(array_keys(self::CONFIGURATION_METHODS), null);
            try {
                $configuration = $client->paymentMethodConfigurations->retrieve($paymentMethodConfigurationId, [], $options);
                foreach (self::CONFIGURATION_METHODS as $key => $stripeCode) {
                    $available = $configuration->{$stripeCode}->available ?? null;
                    $snapshot['paymentMethodConfiguration'][$key] = is_bool($available) ? $available : null;
                }
            } catch (Throwable $e) {
                $snapshot['paymentMethodConfiguration']['error'] = 'configuration_lookup_failed';
            }
        }

        return $snapshot;
    }

    /**
     * Register the storefront domain on the account (or re-validate the
     * existing registration) so Stripe can serve Apple Pay and Google Pay
     * there. Only called by an explicit merchant action.
     *
     * @return array<string, mixed> the `wallets` snapshot after registration
     */
    public function registerDomain(StripeClient $client, ?string $accountId, string $domain, ?string $paymentMethodConfigurationId): array
    {
        $options = $accountId ? ['stripe_account' => $accountId] : [];
        $existing = $client->paymentMethodDomains->all(['domain_name' => $domain, 'limit' => 1], $options)->data[0] ?? null;

        if ($existing) {
            if (!($existing->enabled ?? false)) {
                $client->paymentMethodDomains->update($existing->id, ['enabled' => true], $options);
            }
            $record = $client->paymentMethodDomains->validate($existing->id, [], $options);
        } else {
            $record = $client->paymentMethodDomains->create(['domain_name' => $domain], $options);
        }

        // Stripe's answer to the registration is the domain's current state.
        $snapshot = $this->fetch($client, $accountId, null, $paymentMethodConfigurationId);
        $snapshot['domain'] = $domain;
        $snapshot['domainChecked'] = true;

        return $this->withDomain($snapshot, $record);
    }

    /**
     * The host part of the storefront URL (stores.base_url), or null when
     * the store has none.
     */
    public static function storefrontDomain(int $storeId): ?string
    {
        $url = store_frontend_url($storeId);
        if ($url === '#') {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /**
     * The Payment Method Configuration the currency's checkout uses, if any.
     */
    public static function paymentMethodConfigurationFor(int $storeId, string $currency): ?string
    {
        $method = \App\Models\StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
        if (!$method) {
            return null;
        }
        try {
            $configuration = app(PaymentSettingsService::class)->getEffectiveSettings($method, strtoupper($currency))['configuration'] ?? [];
        } catch (Throwable) {
            return null;
        }

        return StripePaymentSettingsResolver::paymentMethodConfigurationId($configuration['payment_method_configuration_id'] ?? null);
    }

    /**
     * The one rule for whether a wallet is offered: switched on in the
     * store's Stripe settings AND verified usable on the account that
     * charges, for the storefront domain.
     *
     * @param  string  $wallet  applePay|googlePay
     * @return array{available: bool, reason: ?string}
     */
    public static function availability(
        string $wallet,
        bool $enabledInSettings,
        bool $platformMode,
        ?array $accountStatus,
        ?string $storefrontDomain,
        ?string $paymentMethodConfigurationId
    ): array {
        $unavailable = fn (string $reason) => ['available' => false, 'reason' => $reason];

        if (!$enabledInSettings) {
            return $unavailable('wallet_disabled_in_settings');
        }
        if ($storefrontDomain === null) {
            return $unavailable('storefront_domain_missing');
        }
        if ($platformMode) {
            // The legacy platform account has no recorded status; its wallet
            // setup cannot be verified from here.
            return $unavailable('wallet_eligibility_unverified');
        }
        if (!is_array($accountStatus)) {
            return $unavailable('account_unverified');
        }
        $cardPayments = $accountStatus['cardPayments'] ?? null;
        if (empty($accountStatus['chargesEnabled']) || ($cardPayments !== null && $cardPayments !== 'active')) {
            return $unavailable('card_payments_inactive');
        }

        $wallets = self::domainSnapshot($accountStatus, $storefrontDomain);
        if ($wallets === null) {
            // Never checked, checked for a different storefront domain or
            // Stripe account, or too long ago.
            // StripeWalletEligibilityRefresher checks it again in the
            // background.
            return $unavailable('wallet_eligibility_unverified');
        }
        if (empty($wallets['domainId'])) {
            return $unavailable('payment_method_domain_not_registered');
        }
        if (empty($wallets['domainEnabled'])) {
            return $unavailable('payment_method_domain_disabled');
        }
        if (($wallets[$wallet]['status'] ?? null) !== 'active') {
            return $unavailable('payment_method_domain_inactive');
        }

        if ($paymentMethodConfigurationId !== null) {
            $configuration = self::configurationSnapshot($accountStatus, $paymentMethodConfigurationId);
            if ($configuration === null || !is_bool($configuration[$wallet] ?? null)) {
                return $unavailable('wallet_eligibility_unverified');
            }
            if ($configuration[$wallet] === false) {
                return $unavailable('disabled_in_payment_method_configuration');
            }
        }

        return ['available' => true, 'reason' => null];
    }

    /**
     * The recorded domain result when it was checked for this storefront
     * domain on this account and is not older than MAX_AGE_DAYS (a result
     * kept while Stripe could not be read expires then); otherwise null.
     */
    public static function domainSnapshot(?array $accountStatus, ?string $storefrontDomain): ?array
    {
        $wallets = is_array($accountStatus['wallets'] ?? null) ? $accountStatus['wallets'] : null;
        if ($wallets === null || $storefrontDomain === null || empty($wallets['domainChecked'])
            || ($wallets['domain'] ?? null) !== $storefrontDomain
            || (isset($wallets['accountId'], $accountStatus['accountId'])
                && (string) $wallets['accountId'] !== (string) $accountStatus['accountId'])
            || self::expired($wallets['verifiedAt'] ?? null)) {
            return null;
        }

        return $wallets;
    }

    /**
     * The recorded Payment Method Configuration result for this
     * configuration when it was read successfully and is not older than
     * MAX_AGE_DAYS; otherwise null.
     */
    public static function configurationSnapshot(?array $accountStatus, ?string $paymentMethodConfigurationId): ?array
    {
        $configuration = $accountStatus['wallets']['paymentMethodConfiguration'] ?? null;
        if ($paymentMethodConfigurationId === null || !is_array($configuration)
            || ($configuration['id'] ?? null) !== $paymentMethodConfigurationId
            || !empty($configuration['error'])
            || self::expired($configuration['verifiedAt'] ?? ($accountStatus['wallets']['verifiedAt'] ?? null))) {
            return null;
        }

        return $configuration;
    }

    /** A recorded time older than MAX_AGE_DAYS (a missing time never expires). */
    private static function expired(mixed $verifiedAt): bool
    {
        if (!is_string($verifiedAt) || $verifiedAt === '') {
            return false;
        }
        try {
            return \Carbon\Carbon::parse($verifiedAt)->lt(now()->subDays(StripeWalletEligibilityRefresher::MAX_AGE_DAYS));
        } catch (Throwable) {
            return true;
        }
    }

    private function emptySnapshot(?string $domain): array
    {
        return [
            'domain' => $domain,
            'domainChecked' => false,
            'domainId' => null,
            'domainEnabled' => false,
            'applePay' => ['status' => null, 'error' => null],
            'googlePay' => ['status' => null, 'error' => null],
            'link' => ['status' => null, 'error' => null],
            'paymentMethodConfiguration' => null,
            'verifiedAt' => now()->toIso8601String(),
        ];
    }

    private function withDomain(array $snapshot, object $record): array
    {
        $snapshot['domainId'] = isset($record->id) ? (string) $record->id : null;
        $snapshot['domainEnabled'] = (bool) ($record->enabled ?? false);
        foreach (self::DOMAIN_METHODS as $key => $stripeCode) {
            $state = $record->{$stripeCode} ?? null;
            $snapshot[$key] = [
                'status' => isset($state->status) ? (string) $state->status : null,
                // Stripe's explanation when the wallet is inactive (no secrets).
                'error' => isset($state->status_details->error_message)
                    ? (string) $state->status_details->error_message
                    : null,
            ];
        }

        return $snapshot;
    }
}
