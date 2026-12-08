<?php

namespace App\Services;

use App\Models\StorePaymentMethod;
use App\Models\StoreStripeCurrencyConnection;

class StripePaymentSettingsResolver
{
    /**
     * Resolve Stripe settings for a store.
     *
     * This service is intentionally separate from the payment controller.
     * It does not create, authorize, capture, or modify payments.
     */
    public function resolve(int $storeId, ?string $currency = null): array
    {
        $dynamicSettingsEnabled = (bool) config(
            'services.stripe.connect.dynamic_settings_enabled',
            config('services.stripe.dynamic_settings_enabled', false)
        );

        // Preserve the existing payment behavior until explicitly activated.
        if (!$dynamicSettingsEnabled) {
            return [
                'active' => false,
                'reason' => 'dynamic_settings_disabled',
                'storeId' => $storeId,
                'settings' => null,
            ];
        }

        $method = StorePaymentMethod::forStore($storeId)
            ->where('method_code', 'stripe')
            ->first();

        if (!$method) {
            return [
                'active' => false,
                'reason' => 'stripe_method_not_found',
                'storeId' => $storeId,
                'settings' => null,
            ];
        }

        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $inactive = fn (string $reason) => [
            'active' => false, 'reason' => $reason, 'storeId' => $storeId, 'settings' => null,
        ];
        // Legacy platform mode charges the platform account: no connected
        // account, connection record or OAuth credentials are involved.
        $platformMode = !StripeConnectAccountResolver::connectEnabled();

        $connection = null;
        if ($currency !== null && !$platformMode) {
            try {
                $connection = app(StripeCurrencyConnectionResolver::class)->resolve($storeId, $currency);
            } catch (\RuntimeException) {
                // Tenant and central records disagree (store, account or environment).
                return $inactive('stripe_currency_connection_inconsistent');
            }

            if (!$connection || empty($connection['isConnected'])) {
                // A record that exists but fails validation is not "missing".
                return $inactive(
                    StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->exists()
                        ? 'stripe_currency_connection_invalid'
                        : 'stripe_currency_connection_missing'
                );
            }
        }

        // Same per-currency enablement as the storefront/dashboard listings:
        // currencySettings[currency] together with the currency's connection
        // (connect mode). The parent store_payment_methods.is_enabled /
        // is_configured flags are the legacy store-wide switch and do not
        // decide a currency that has its own settings.
        $effective = app(PaymentSettingsService::class)->getEffectiveSettings($method, $currency);

        if (!$effective['isEnabled'] || !$effective['isConfigured']) {
            return $inactive('stripe_not_enabled_or_configured');
        }

        if ($platformMode) {
            // The environment is the platform key pair's own mode; a pair
            // mixing test and live is never used.
            $platform = StripePlatformKeys::legacy();
            if ($platform['key'] === null) {
                return $inactive($platform['reason'] === StripePlatformKeys::MISMATCH
                    ? StripePlatformKeys::MISMATCH
                    : 'stripe_platform_not_configured');
            }
            $credentials = ['livemode' => $platform['environment'] === 'live'];
        } else {
            $credentials = $connection['credentials'] ?? ($method->credentials ?? []);
            if (
                empty($credentials['stripe_user_id']) ||
                empty($credentials['access_token']) ||
                !array_key_exists('livemode', $credentials)
            ) {
                return $inactive('stripe_connection_credentials_incomplete');
            }
        }

        $configuration = $effective['configuration'];

        $transactionType = $configuration['transaction_type']
            ?? 'authorize_only';

        // Accept only explicitly supported transaction types.
        if (!in_array(
            $transactionType,
            ['authorize_capture', 'authorize_only'],
            true
        )) {
            $transactionType = 'authorize_only';
        }

        $paymentMethods = $configuration['payment_methods'] ?? [];

        $livemode = (bool) ($connection['livemode'] ?? $credentials['livemode']);

        // Each option is decided on its own rules (StripeWalletEligibilityService
        // and the *Availability methods below); one option's failure never
        // turns another off.
        $paymentMethodConfigurationId = self::paymentMethodConfigurationId(
            $configuration['payment_method_configuration_id'] ?? null
        );
        $storefrontDomain = StripeWalletEligibilityService::storefrontDomain($storeId);
        $accountStatus = $connection['accountStatus'] ?? null;

        $card = self::cardAvailability(
            (bool) ($paymentMethods['card'] ?? true),
            $platformMode,
            $accountStatus,
            $paymentMethodConfigurationId
        );
        $link = self::linkAvailability(
            (bool) ($configuration['stripe_link_enabled'] ?? false),
            (bool) ($paymentMethods['link'] ?? false),
            $platformMode,
            $accountStatus,
            $storefrontDomain,
            $paymentMethodConfigurationId
        );
        // Apple Pay and Google Pay: switched on in the settings AND verified
        // usable on the charging account for the storefront domain.
        $wallets = [];
        // The same rule with the switch taken as on: whether the account and
        // domain would serve the wallet (wallet provider enable).
        $walletEligibility = [];
        foreach (StripeWalletEligibilityService::WALLETS as $walletKey => $walletCode) {
            $wallets[$walletKey] = StripeWalletEligibilityService::availability(
                $walletKey,
                (bool) ($paymentMethods[$walletCode] ?? false),
                $platformMode,
                $connection['accountStatus'] ?? null,
                $storefrontDomain,
                $paymentMethodConfigurationId
            );
            $walletEligibility[$walletKey] = StripeWalletEligibilityService::availability(
                $walletKey,
                true,
                $platformMode,
                $connection['accountStatus'] ?? null,
                $storefrontDomain,
                $paymentMethodConfigurationId
            );
        }
        // Eligibility that is missing, stale or recorded for another domain,
        // account or configuration is checked again after this response
        // (StripeWalletEligibilityRefresher), for every option the settings
        // switch on. This response keeps the latest verified, never assumed,
        // result and never waits for Stripe.
        if (!$platformMode && $connection !== null && $currency !== null) {
            try {
                app(StripeWalletEligibilityRefresher::class)->scheduleIfNeeded(
                    $storeId,
                    $currency,
                    $connection,
                    $storefrontDomain,
                    $paymentMethodConfigurationId,
                    StripeWalletEligibilityRefresher::wantedOptions($configuration)
                );
            } catch (\Throwable $exception) {
                \Illuminate\Support\Facades\Log::warning('Stripe eligibility refresh could not be scheduled.', [
                    'store_id' => $storeId,
                    'currency' => $currency,
                    'exception_type' => get_class($exception),
                ]);
            }
        }
        $adaptivePricing = self::adaptivePricingAvailability(
            (bool) ($configuration['adaptive_pricing_enabled'] ?? false),
            $transactionType,
            $platformMode,
            $accountStatus
        );

        return [
            'active' => true,
            'reason' => null,
            'storeId' => $storeId,
            'environment' => $livemode ? 'live' : 'sandbox',
            // What checkout actually applies, with the reason when a saved
            // setting cannot take effect. Storefront, place-order and the
            // Checkout Session endpoint all read these.
            'effective' => [
                'card' => $card['available'],
                'cardUnavailableReason' => $card['reason'],
                'link' => $link['available'],
                'linkUnavailableReason' => $link['reason'],
                'adaptivePricing' => $adaptivePricing['available'],
                'adaptivePricingUnavailableReason' => $adaptivePricing['reason'],
                'applePay' => $wallets['applePay']['available'],
                'applePayUnavailableReason' => $wallets['applePay']['reason'],
                'googlePay' => $wallets['googlePay']['available'],
                'googlePayUnavailableReason' => $wallets['googlePay']['reason'],
            ],
            // Account and domain eligibility of each wallet whatever its
            // settings switch ({available, reason}); effective above is what
            // checkout applies.
            'walletEligibility' => $walletEligibility,
            'settings' => [
                'transactionType' => $transactionType,
                'testMode' => !$livemode,
                'statementDescriptor' => $configuration['statement_descriptor'] ?? null,
                'createCustomerOnPaymentAttempt' => (bool) (
                    $configuration['create_customer_on_payment_attempt'] ?? false
                ),
                'sendReceiptEmail' => (bool) (
                    $configuration['send_receipt_email'] ?? false
                ),
                'sortPaymentMethodsFirst' => (bool) (
                    $configuration['sort_payment_methods_first'] ?? false
                ),
                'stripeLinkEnabled' => (bool) (
                    $configuration['stripe_link_enabled'] ?? false
                ),
                // Stripe Adaptive Pricing works only with Checkout Sessions
                // and automatic capture (manual capture turns it off): true
                // only when both hold. The PaymentIntent checkout never
                // applies it.
                'adaptivePricingEnabled' => $adaptivePricing['available'],
                'savedCardsEnabled' => (bool) (
                    $configuration['saved_cards_enabled'] ?? false
                ),
                'paymentMethodConfigurationId' => $paymentMethodConfigurationId,
                'paymentMethods' => [
                    'card' => (bool) ($paymentMethods['card'] ?? true),
                    'applePay' => (bool) ($paymentMethods['apple_pay'] ?? false),
                    'googlePay' => (bool) ($paymentMethods['google_pay'] ?? false),
                    'link' => (bool) ($paymentMethods['link'] ?? false),
                ],
            ],
        ];
    }

    /**
     * The one rule for whether Stripe Link is offered and accepted: the
     * store's Link switch AND its Link payment method must both be on, and in
     * Connect mode the connected account must have Stripe's link_payments
     * capability active (recorded in its account status snapshot; refreshed
     * by account.updated or stripe:refresh-account-status). In platform mode
     * the platform's own Stripe settings decide.
     *
     * @return array{available: bool, reason: ?string}
     */
    public static function linkAvailability(
        bool $stripeLinkEnabled,
        bool $linkMethodEnabled,
        bool $platformMode,
        ?array $accountStatus,
        ?string $storefrontDomain = null,
        ?string $paymentMethodConfigurationId = null
    ): array {
        if (!$stripeLinkEnabled) {
            return ['available' => false, 'reason' => 'stripe_link_disabled'];
        }
        if (!$linkMethodEnabled) {
            return ['available' => false, 'reason' => 'link_payment_method_disabled'];
        }
        if (!$platformMode) {
            $capability = is_array($accountStatus) ? ($accountStatus['linkPayments'] ?? null) : null;
            if ($capability === null) {
                return ['available' => false, 'reason' => 'link_capability_unverified'];
            }
            if ($capability !== 'active') {
                return ['available' => false, 'reason' => 'link_capability_inactive'];
            }

            // Stripe's own verified answers for this account withhold Link:
            // off in the Payment Method Configuration, or the storefront's
            // registered payment method domain disabled or with Link
            // inactive. An unregistered or not yet checked domain does not
            // (Link has always been offered on the capability alone; Stripe
            // recommends registering the domain).
            $configuration = StripeWalletEligibilityService::configurationSnapshot($accountStatus, $paymentMethodConfigurationId);
            if ($configuration !== null && ($configuration['link'] ?? null) === false) {
                return ['available' => false, 'reason' => 'disabled_in_payment_method_configuration'];
            }
            $domain = StripeWalletEligibilityService::domainSnapshot($accountStatus, $storefrontDomain);
            if ($domain !== null && !empty($domain['domainId'])) {
                if (empty($domain['domainEnabled'])) {
                    return ['available' => false, 'reason' => 'payment_method_domain_disabled'];
                }
                if (isset($domain['link']['status']) && $domain['link']['status'] !== 'active') {
                    return ['available' => false, 'reason' => 'payment_method_domain_inactive'];
                }
            }
        }

        return ['available' => true, 'reason' => null];
    }

    /**
     * Card: switched on in the settings, and not switched off in the
     * Payment Method Configuration as Stripe reported it. Card needs no
     * payment method domain. Whether the account can take card payments at
     * all (charges, card_payments) decides whether Stripe is offered at all
     * (StripeAccountStatusService::evaluate), so it is not repeated here.
     *
     * @return array{available: bool, reason: ?string}
     */
    public static function cardAvailability(bool $enabledInSettings, bool $platformMode, ?array $accountStatus, ?string $paymentMethodConfigurationId): array
    {
        if (!$enabledInSettings) {
            return ['available' => false, 'reason' => 'card_disabled_in_settings'];
        }
        if (!$platformMode) {
            $configuration = StripeWalletEligibilityService::configurationSnapshot($accountStatus, $paymentMethodConfigurationId);
            if ($configuration !== null && ($configuration['card'] ?? null) === false) {
                return ['available' => false, 'reason' => 'disabled_in_payment_method_configuration'];
            }
        }

        return ['available' => true, 'reason' => null];
    }

    /**
     * Adaptive Pricing applies only to Checkout Sessions with automatic
     * capture. Authorize-only stays authorize-only; Adaptive Pricing is then
     * reported as unavailable rather than switching the capture method.
     *
     * @return array{available: bool, reason: ?string}
     */
    public static function adaptivePricingAvailability(bool $enabled, string $transactionType, bool $platformMode = true, ?array $accountStatus = null): array
    {
        if (!$enabled) {
            return ['available' => false, 'reason' => 'adaptive_pricing_disabled'];
        }
        if ($transactionType !== 'authorize_capture') {
            return ['available' => false, 'reason' => 'requires_authorize_capture'];
        }
        if (!$platformMode) {
            // Requested only on an account verified to take charges. Stripe
            // exposes no eligibility flag for Adaptive Pricing itself: it
            // applies it per Checkout Session where eligible (settlement
            // currency, customer location) and shows the original currency
            // otherwise, so nothing else can be verified in advance.
            if (!is_array($accountStatus)) {
                return ['available' => false, 'reason' => 'account_unverified'];
            }
            if (empty($accountStatus['chargesEnabled'])) {
                return ['available' => false, 'reason' => 'charges_disabled'];
            }
        }

        return ['available' => true, 'reason' => null];
    }

    /** A well-formed Payment Method Configuration ID, or null. */
    public static function paymentMethodConfigurationId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^pmc_[A-Za-z0-9]+$/', $value) === 1 ? $value : null;
    }

    /**
     * Check whether dynamic Stripe settings are active for a store.
     */
    public function isActive(int $storeId, ?string $currency = null): bool
    {
        return $this->resolve($storeId, $currency)['active'];
    }
}
