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

        return [
            'active' => true,
            'reason' => null,
            'storeId' => $storeId,
            'environment' => $livemode ? 'live' : 'sandbox',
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
                // Stripe Adaptive Pricing only works with Stripe Checkout
                // Sessions; this integration charges PaymentIntents in the
                // store's own currencies, so it is never in effect.
                'adaptivePricingEnabled' => false,
                'savedCardsEnabled' => (bool) (
                    $configuration['saved_cards_enabled'] ?? false
                ),
                'paymentMethodConfigurationId' => self::paymentMethodConfigurationId(
                    $configuration['payment_method_configuration_id'] ?? null
                ),
                'paymentMethods' => [
                    'card' => (bool) ($paymentMethods['card'] ?? true),
                    'applePay' => (bool) ($paymentMethods['apple_pay'] ?? false),
                    'googlePay' => (bool) ($paymentMethods['google_pay'] ?? false),
                    'link' => (bool) ($paymentMethods['link'] ?? false),
                ],
            ],
        ];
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
