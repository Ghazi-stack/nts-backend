<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\StorePaymentMethod;
use App\Services\PaymentSettingsService;
use App\Services\StripeConnectAccountResolver;
use App\Services\StripePaymentSettingsResolver;
use Illuminate\Http\Request;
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

        $paymentOptions = null;
        $stripePublicContext = null;
        if ($methodCode === 'stripe') {
            $stripeCurrency = $currency ?? app(\App\Services\StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
            try {
                if (!\App\Services\StripeConnectAccountResolver::connectEnabled()) {
                    // Legacy platform mode: Stripe.js must use the platform
                    // publishable key with no connected-account context.
                    $publishableKey = config('services.stripe.key');
                    if (!is_string($publishableKey) || $publishableKey === '') {
                        return null;
                    }
                    $stripePublicContext = [
                        'stripeAccountId' => null,
                        'publishableKey' => $publishableKey,
                        'stripeAccountMode' => 'platform',
                        'stripeEnvironment' => str_starts_with($publishableKey, 'pk_live_') ? 'live' : 'sandbox',
                        'stripeCurrency' => $stripeCurrency,
                    ];
                } else {
                    // Match the account and environment against the central store
                    // registry, as the existing Stripe payment flow does. This
                    // also hides Stripe when the connected account cannot
                    // charge in this currency.
                    $this->stripeConnect->optionsForRequest($request, true, $stripeCurrency);
                    $connection = app(\App\Services\StripeCurrencyConnectionResolver::class)
                        ->resolveForRequest($request, $stripeCurrency);
                    $publishableKey = $connection
                        ? config("services.stripe.connect.{$connection['environment']}.key")
                        : null;
                    if (!$connection || !is_string($publishableKey) || $publishableKey === '') {
                        return null;
                    }

                    $stripePublicContext = [
                        'stripeAccountId' => $connection['stripeAccountId'],
                        'publishableKey' => $publishableKey,
                        'stripeAccountMode' => 'connect',
                        'stripeEnvironment' => $connection['environment'],
                        'stripeCurrency' => $stripeCurrency,
                    ];
                }
            } catch (Throwable) {
                return null;
            }

            $stripeResolved ??= $this->stripeSettings->resolve(
                $storeId,
                $stripeCurrency
            );

            if ($stripeResolved['active'] ?? false) {
                $settings = $stripeResolved['settings'] ?? [];
            } elseif (($stripeResolved['reason'] ?? null) === 'dynamic_settings_disabled') {
                // The dynamic-settings flag is off: checkout still charges with
                // the default Stripe settings (OrderController), so Stripe stays
                // available. Enablement, configuration and the account/key
                // checks above have already been applied.
                $settings = $this->defaultStripeSettings();
            } else {
                return null;
            }
            $configuredOptions = $settings['paymentMethods'] ?? [];
            $wallets = collect([
                'apple_pay' => 'applePay',
                'google_pay' => 'googlePay',
            ]);

            $walletAvailable = [];
            foreach ($wallets as $walletCode => $optionName) {
                $providers = $this->paymentSettings->getWalletProviders(
                    $storeId,
                    $walletCode
                );
                $stripeProvider = collect($providers)->firstWhere(
                    'providerCode',
                    'stripe'
                );
                $walletAvailable[$optionName] = (bool) (
                    ($configuredOptions[$optionName] ?? false)
                    && ($stripeProvider['isEnabled'] ?? false)
                    && ($stripeProvider['isAvailable'] ?? false)
                    && ($stripeProvider['isConnected'] ?? false)
                );
            }

            $paymentOptions = [
                'card' => (bool) ($configuredOptions['card'] ?? false),
                'applePay' => $walletAvailable['applePay'],
                'googlePay' => $walletAvailable['googlePay'],
                'link' => (bool) (
                    ($settings['stripeLinkEnabled'] ?? false)
                    && ($configuredOptions['link'] ?? false)
                ),
            ];

            if (!in_array(true, $paymentOptions, true)) {
                return null;
            }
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
