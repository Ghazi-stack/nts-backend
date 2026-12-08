<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\StorePaymentMethod;
use App\Models\StorePaymentMethodProvider;
use App\Services\PaymentSettingsService;
use App\Services\StripeConnectAccountResolver;
use App\Services\StripePaymentSettingsResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class StorefrontPaymentMethodController extends Controller
{
    public function __construct(
        private PaymentSettingsService $paymentSettings,
        private StripePaymentSettingsResolver $stripeSettings,
        private StripeConnectAccountResolver $stripeConnect
    ) {}

    public function index(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'country' => ['nullable', 'string', 'size:2', 'alpha'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Store ID = stores.legacy_store_id of the X-Store-Hash store.
        $storeId = (int) app(\App\Services\StoreIdentity::class)->storeIdForRequest($request);
        if ($storeId < 1) {
            return response()->json([
                'status' => false,
                'message' => 'The resolved store has no valid tenant store ID.',
            ], 400);
        }

        $currency = $request->query('currency');
        $country = $request->query('country');
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $country = $country !== null ? strtoupper(trim($country)) : null;

        try {
            $checkout = $this->checkoutPaymentMethods($request, $storeId, $currency, $country);

            return response()->json([
                'status' => true,
                'message' => 'Storefront payment methods retrieved successfully.',
                'data' => [
                    'storeId' => $storeId,
                    'currency' => $currency,
                    'chargeCurrency' => $checkout['chargeCurrency'],
                    'country' => $country,
                    'paymentMethods' => array_column($checkout['methods'], 'data'),
                ],
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve storefront payment methods.',
            ], 500);
        }
    }

    /**
     * Checkout payment methods for a selected store currency, applying the
     * BigCommerce multi-currency rules. Shared by this endpoint and the
     * dashboard currency list (GET /api/dashboard/currencies).
     *
     * - Default currency: its eligible methods, including store-wide settings.
     * - Display-only currency: charged in the enabled default currency
     *   (OrderController::resolveChargeCurrency), so the default's methods.
     * - Additional transactional currency: only methods configured for it.
     * - A code that is not one of the store's currencies keeps the previous
     *   behavior (evaluated as given).
     *
     * @return array{chargeCurrency: ?string, methods: array<int, array{method: StorePaymentMethod, data: array}>}
     */
    public function checkoutPaymentMethods(
        Request $request,
        int $storeId,
        ?string $currency,
        ?string $country = null
    ): array {
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;

        // No currency selected: checkout charges the store default currency,
        // so resolve that currency's settings instead of store-wide flags
        // that ignore currencySettings. Stores without a default keep the
        // previous currency-less behavior.
        if ($currency === null) {
            $default = Currency::where('store_id', $storeId)
                ->where('is_default', true)
                ->where('enabled', true)
                ->first();
            $currency = $default ? strtoupper((string) $default->code) : null;
        }

        $chargeCurrency = $currency;
        $currencySpecificOnly = false;

        $selected = $currency !== null
            ? Currency::where('store_id', $storeId)->where('code', $currency)->first()
            : null;

        if ($selected && !$selected->is_default) {
            if ($selected->isDisplayOnly()) {
                $default = Currency::where('store_id', $storeId)
                    ->where('is_default', true)
                    ->where('enabled', true)
                    ->first();

                if (!$default) {
                    return ['chargeCurrency' => null, 'methods' => []];
                }

                $chargeCurrency = strtoupper((string) $default->code);
            } else {
                $currencySpecificOnly = true;
            }
        }

        $methods = $this->availablePaymentMethods($request, $storeId, $chargeCurrency, $country);

        if ($currencySpecificOnly) {
            $methods = array_values(array_filter(
                $methods,
                fn (array $entry) => $this->paymentSettings
                    ->getEffectiveSettings($entry['method'], $chargeCurrency)['isCurrencySpecific']
            ));
        }

        return ['chargeCurrency' => $chargeCurrency, 'methods' => $methods];
    }

    /**
     * Payment methods a shopper can actually use at checkout for this store,
     * currency and country: enabled, configured, catalogued and, for Stripe,
     * connected and able to charge.
     *
     * @return array<int, array{method: StorePaymentMethod, data: array}>
     */
    public function availablePaymentMethods(
        Request $request,
        int $storeId,
        ?string $currency,
        ?string $country = null
    ): array {
        if ($currency !== null) {
            // A connection saved while Stripe could not be read activates
            // here once its account is verified (throttled, read-only).
            $this->stripeConnect->verifyAwaitingActivation($storeId, $currency);
        }

        $methods = $this->paymentSettings->getStorefrontMethods(
            $storeId,
            $currency,
            $country
        );

        $available = [];
        $stripeResolved = null;

        foreach ($methods as $method) {
            $methodData = $this->formatMethod(
                $method,
                $request,
                $storeId,
                $currency,
                $stripeResolved
            );

            if ($methodData !== null) {
                $available[] = ['method' => $method, 'data' => $methodData];
            }
        }

        // "Sort payment methods first": the store lists Stripe before its
        // other payment methods (otherwise the usual category order).
        if (($stripeResolved['active'] ?? false)
            && ($stripeResolved['settings']['sortPaymentMethodsFirst'] ?? false)) {
            usort($available, fn (array $a, array $b) => (int) ($b['method']->method_code === 'stripe')
                <=> (int) ($a['method']->method_code === 'stripe'));
        }

        return $available;
    }

    private function formatMethod(
        StorePaymentMethod $method,
        Request $request,
        int $storeId,
        ?string $currency,
        ?array &$stripeResolved
    ): ?array {
        $methodCode = $method->method_code;
        $catalog = $this->paymentSettings->getCatalogMethod($methodCode);
        $effective = $this->paymentSettings->getEffectiveSettings(
            $method,
            $currency
        );

        // Do not publish unknown methods whose storefront behavior is undefined.
        if (!$catalog) {
            return null;
        }

        // PayPal's current settings only establish that credentials were
        // entered; this repository has no verification or payment flow for it.
        if ($methodCode === 'paypal') {
            return null;
        }

        // Apple Pay / Google Pay run on the currency's Stripe account: a
        // wallet's own row is listed only while that currency's Stripe
        // settings make the wallet available (the merchant's preference and
        // Stripe's eligibility), never on a stale store-wide row alone.
        if (in_array($methodCode, ['apple_pay', 'google_pay'], true)) {
            $stripeCurrency = $currency ?? app(\App\Services\StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
            if (!$stripeCurrency) {
                return null;
            }
            $stripeResolved ??= $this->stripeSettings->resolve($storeId, $stripeCurrency);
            $option = $methodCode === 'apple_pay' ? 'applePay' : 'googlePay';
            if (!($stripeResolved['active'] ?? false) || !($stripeResolved['effective'][$option] ?? false)) {
                return null;
            }
        }

        $paymentOptions = null;
        $stripePublicContext = null;
        if ($methodCode === 'stripe') {
            $availability = $this->stripeAvailability($request, $storeId, $currency, $stripeResolved);
            if (!$availability['available']) {
                // Never silent: the same reason is reported by the dashboard.
                Log::info('Stripe omitted from storefront payment methods.', [
                    'store_id' => $storeId,
                    'currency' => $availability['currency'],
                    'reason' => $availability['reason'],
                ]);

                return null;
            }
            $paymentOptions = $availability['paymentOptions'];
            $stripePublicContext = $availability['context'];
        }
        $result = [
            'methodCode' => $methodCode,
            'category' => $method->category,
            'displayName' => $method->display_name ?: $catalog['displayName'],
            'description' => $catalog['description'] ?? null,
            'icon' => $catalog['icon'] ?? null,
            'isEnabled' => true,
            'isConfigured' => true,
            'isAvailable' => true,
            'availableCountries' => $this->formatCountries(
                $effective['availableCountries']
            ),
            'supportedCurrencies' => array_values(
                $method->available_currencies ?? []
            ),
        ];

        if ($paymentOptions !== null) {
            $result['paymentOptions'] = $paymentOptions;
            $result['paymentOptionReasons'] = $availability['paymentOptionReasons'] ?? null;
            $result = array_merge($result, $stripePublicContext ?? []);
        }

        // These merchant-authored instructions are intended for shoppers.
        // Other configuration, including credentials and provider settings,
        // is deliberately excluded from the storefront response.
        $instructionKeys = [
            'bank_deposit' => 'account_information',
            'cash_on_delivery' => 'delivery_information',
            'check' => 'payment_information',
            'money_order' => 'payment_information',
            'pay_in_store' => 'payment_information',
        ];
        $instructionKey = $instructionKeys[$methodCode] ?? null;
        $instructions = $instructionKey
            ? ($effective['configuration'][$instructionKey] ?? null)
            : null;

        if (is_string($instructions) && trim($instructions) !== '') {
            $result['paymentInstructions'] = $instructions;
        }

        return $result;
    }

    /**
     * Stripe-specific storefront checks for a currency that already passed
     * the shared method filters (enabled/configured, currency, country).
     * The single source for whether Stripe can be offered, used by the
     * storefront list and the dashboard. Returns the public Stripe.js
     * context and payment options, or the reason Stripe is unavailable.
     *
     * @return array{available: bool, reason: ?string, currency: ?string, context: ?array, paymentOptions: ?array}
     */
    public function stripeAvailability(
        Request $request,
        int $storeId,
        ?string $currency,
        ?array &$stripeResolved = null
    ): array {
        $stripeCurrency = $currency ?? app(\App\Services\StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
        $unavailable = fn (string $reason) => [
            'available' => false, 'reason' => $reason, 'currency' => $stripeCurrency,
            'context' => null, 'paymentOptions' => null, 'paymentOptionReasons' => null,
        ];

        if (!StripeConnectAccountResolver::connectEnabled()) {
            // Legacy platform mode: Stripe.js must use the platform
            // publishable key with no connected-account context. The key and
            // secret must be of the same mode (never test mixed with live).
            $platform = \App\Services\StripePlatformKeys::legacy();
            if ($platform['key'] === null) {
                return $unavailable($platform['reason']);
            }
            $publishableKey = $platform['key'];
            $context = [
                'stripeAccountId' => null,
                'publishableKey' => $publishableKey,
                'stripeAccountMode' => 'platform',
                'stripeEnvironment' => $platform['environment'],
                'stripeCurrency' => $stripeCurrency,
            ];
        } else {
            if (!$stripeCurrency) {
                return $unavailable('currency_unresolved');
            }
            // Match the account and environment against the central store
            // registry, as the Stripe payment flow does. This also hides
            // Stripe when the connected account cannot charge in this currency.
            try {
                $options = $this->stripeConnect->optionsForRequest($request, true, $stripeCurrency);
                $connection = app(\App\Services\StripeCurrencyConnectionResolver::class)
                    ->resolveForRequest($request, $stripeCurrency);
            } catch (\App\Exceptions\StripeAccountUnavailableException $e) {
                return $unavailable($e->reason ?? 'account_unavailable');
            } catch (Throwable $e) {
                return $unavailable(str_contains($e->getMessage(), 'API secret is not configured')
                    ? 'platform_secret_missing'
                    : 'connection_error');
            }
            if (!$connection) {
                return $unavailable('not_connected');
            }
            // Direct charges: Stripe.js uses the PLATFORM publishable key of
            // the connection's environment together with the connected
            // account ID (stripeAccount). Never a key of the other mode.
            $platform = \App\Services\StripePlatformKeys::connect((string) $connection['environment']);
            if ($platform['key'] === null) {
                return $unavailable($platform['reason']);
            }
            $publishableKey = $platform['key'];

            // Connect mode always charges the currency's connected account
            // (optionsForRequest never falls back to the platform account).
            if (empty($options['stripe_account'])
                || !hash_equals((string) $connection['stripeAccountId'], (string) $options['stripe_account'])) {
                return $unavailable('account_unavailable');
            }
            $context = [
                'stripeAccountId' => $connection['stripeAccountId'],
                'publishableKey' => $publishableKey,
                'stripeAccountMode' => 'connect',
                'stripeEnvironment' => $connection['environment'],
                'stripeCurrency' => $stripeCurrency,
                // Kept for compatibility: the platform fallback was removed.
                'sandboxPlatformFallback' => false,
            ];
        }

        $stripeResolved ??= $this->stripeSettings->resolve($storeId, $stripeCurrency);

        if ($stripeResolved['active'] ?? false) {
            $settings = $stripeResolved['settings'] ?? [];
            $effective = $stripeResolved['effective'] ?? [];
        } elseif (($stripeResolved['reason'] ?? null) === 'dynamic_settings_disabled') {
            // The dynamic-settings flag is off: checkout still charges with
            // the default Stripe settings (OrderController), so Stripe stays
            // available. Enablement, configuration and the account/key
            // checks above have already been applied. That checkout charges
            // cards only, so Link, Adaptive Pricing and the wallets (which
            // need verified account and domain eligibility) are off.
            $settings = $this->defaultStripeSettings();
            $effective = [
                'link' => false, 'linkUnavailableReason' => 'dynamic_settings_disabled',
                'adaptivePricing' => false,
                'applePay' => false, 'applePayUnavailableReason' => 'dynamic_settings_disabled',
                'googlePay' => false, 'googlePayUnavailableReason' => 'dynamic_settings_disabled',
            ];
        } else {
            return $unavailable((string) ($stripeResolved['reason'] ?? 'stripe_settings_inactive'));
        }

        $configuredOptions = $settings['paymentMethods'] ?? [];
        $optionReasons = [
            // StripePaymentSettingsResolver::cardAvailability() (the settings
            // switch and the Payment Method Configuration); the switch alone
            // when dynamic settings are off.
            'card' => array_key_exists('card', $effective)
                ? (($effective['card'] ?? false) ? null : ($effective['cardUnavailableReason'] ?? 'card_disabled_in_settings'))
                : (($configuredOptions['card'] ?? false) ? null : 'card_disabled_in_settings'),
            'link' => ($effective['link'] ?? false) ? null : ($effective['linkUnavailableReason'] ?? 'stripe_link_disabled'),
        ];
        $walletAvailable = [];
        foreach (['apple_pay' => 'applePay', 'google_pay' => 'googlePay'] as $walletCode => $optionName) {
            // StripePaymentSettingsResolver: switched on in the Stripe
            // settings AND verified usable on the charging account for the
            // storefront domain (StripeWalletEligibilityService).
            // The merchant's preference is that currency's Stripe setting
            // (paymentMethods.applePay / googlePay, saved by PUT
            // stripe/configuration and the wallet provider endpoints); a
            // store-wide provider record never overrides it.
            $available = (bool) ($effective[$optionName] ?? false);
            $reason = $available ? null : ($effective[$optionName . 'UnavailableReason'] ?? 'wallet_disabled_in_settings');
            $walletAvailable[$optionName] = $available;
            $optionReasons[$optionName] = $reason;
        }

        $paymentOptions = [
            'card' => array_key_exists('card', $effective)
                ? (bool) $effective['card']
                : (bool) ($configuredOptions['card'] ?? false),
            'applePay' => $walletAvailable['applePay'],
            'googlePay' => $walletAvailable['googlePay'],
            // StripePaymentSettingsResolver::linkAvailability(): the Link
            // switch, the Link method and the account's Link capability.
            'link' => (bool) ($effective['link'] ?? false),
        ];

        if (!in_array(true, $paymentOptions, true)) {
            return $unavailable('no_payment_options_enabled');
        }

        // Read by the Checkout Session flow only (Phase 2); never true with
        // authorize-only (manual capture).
        $paymentOptions['adaptivePricing'] = (bool) ($effective['adaptivePricing'] ?? false);

        // Public Stripe.js options (no credentials): saved cards for
        // signed-in shoppers, and the Payment Method Configuration that the
        // Payment Element must use so it matches the server's PaymentIntent.
        $context['savedCardsEnabled'] = (bool) ($settings['savedCardsEnabled'] ?? false);
        $context['paymentMethodConfigurationId'] = $settings['paymentMethodConfigurationId'] ?? null;
        // Show Stripe's payment methods before the store's other methods.
        $context['sortPaymentMethodsFirst'] = (bool) ($settings['sortPaymentMethodsFirst'] ?? false);

        return [
            'available' => true, 'reason' => null, 'currency' => $stripeCurrency,
            'context' => $context, 'paymentOptions' => $paymentOptions,
            // Why each option that is off cannot be used (null when usable).
            'paymentOptionReasons' => [
                'card' => $optionReasons['card'],
                'applePay' => $optionReasons['applePay'],
                'googlePay' => $optionReasons['googlePay'],
                'link' => $optionReasons['link'],
                'adaptivePricing' => $paymentOptions['adaptivePricing']
                    ? null
                    : ($effective['adaptivePricingUnavailableReason'] ?? 'dynamic_settings_disabled'),
            ],
        ];
    }

    /**
     * Whether the storefront offers Stripe for this currency (and country),
     * computed by the storefront's own resolution, with the reason when it
     * does not. Shown by the dashboard so both always agree.
     *
     * @return array{isAvailable: bool, unavailableReason: ?string, chargeCurrency: ?string}
     */
    public function stripeStorefrontStatus(
        Request $request,
        int $storeId,
        ?string $currency,
        ?string $country = null
    ): array {
        $checkout = $this->checkoutPaymentMethods($request, $storeId, $currency, $country);
        $chargeCurrency = $checkout['chargeCurrency'];
        $status = fn (?string $reason) => [
            'isAvailable' => $reason === null,
            'unavailableReason' => $reason,
            'chargeCurrency' => $chargeCurrency,
        ];

        foreach ($checkout['methods'] as $entry) {
            if ($entry['method']->method_code === 'stripe') {
                // The storefront's own account and option resolution, so the
                // dashboard shows the same connected account, environment
                // and effective payment options (Link included).
                $availability = $this->stripeAvailability($request, $storeId, $chargeCurrency);

                return $status(null) + [
                    'stripeAccountId' => $availability['context']['stripeAccountId'] ?? null,
                    'stripeAccountMode' => $availability['context']['stripeAccountMode'] ?? null,
                    'stripeEnvironment' => $availability['context']['stripeEnvironment'] ?? null,
                    'paymentOptions' => $availability['paymentOptions'],
                    'paymentOptionReasons' => $availability['paymentOptionReasons'] ?? null,
                ];
            }
        }

        // Explain the first check that removed Stripe, in storefront order.
        if ($chargeCurrency === null && $currency !== null) {
            // Display-only currency without an enabled default to charge in.
            return $status('no_default_currency');
        }
        $method = StorePaymentMethod::forStore($storeId)->where('method_code', 'stripe')->first();
        if (!$method) {
            return $status('stripe_method_not_found');
        }
        $effective = $this->paymentSettings->getEffectiveSettings($method, $chargeCurrency);
        if (!empty($effective['connectionError'])) {
            return $status($effective['connectionError']);
        }
        if (!$effective['isEnabled'] || !$effective['isConfigured']) {
            return $status('not_enabled_or_configured_for_currency');
        }
        if ($chargeCurrency !== null && !$this->paymentSettings->acceptsCurrency($method, $chargeCurrency)) {
            return $status('currency_not_in_available_currencies');
        }
        $availability = $this->stripeAvailability($request, $storeId, $chargeCurrency);
        if (!$availability['available']) {
            return $status($availability['reason']);
        }

        // Remaining storefront filters: country, or not configured
        // specifically for an additional transactional currency.
        return $status($country !== null ? 'not_available_in_country' : 'not_configured_for_currency');
    }

    /** config/stripe_payment.php defaults, in the resolver's settings shape. */
    private function defaultStripeSettings(): array
    {
        $defaults = config('stripe_payment.defaults', []);
        $paymentMethods = $defaults['payment_methods'] ?? [];

        return [
            'stripeLinkEnabled' => (bool) ($defaults['stripe_link_enabled'] ?? false),
            'paymentMethods' => [
                'card' => (bool) ($paymentMethods['card'] ?? true),
                'applePay' => (bool) ($paymentMethods['apple_pay'] ?? false),
                'googlePay' => (bool) ($paymentMethods['google_pay'] ?? false),
                'link' => (bool) ($paymentMethods['link'] ?? false),
            ],
        ];
    }

    private function formatCountries(?array $availability): ?array
    {
        if ($availability === null) {
            return null;
        }

        return [
            'allCountries' => (bool) ($availability['all_countries'] ?? false),
            'countries' => array_values($availability['countries'] ?? []),
        ];
    }
}
