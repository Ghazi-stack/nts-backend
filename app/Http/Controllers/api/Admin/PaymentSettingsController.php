<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Services\PaymentSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\StripeAccountDisconnector;

class PaymentSettingsController extends Controller
{
    protected PaymentSettingsService $paymentSettings;

    protected StripeAccountDisconnector $stripeDisconnector;

    public function __construct(PaymentSettingsService $paymentSettings, StripeAccountDisconnector $stripeDisconnector)
    {
        $this->paymentSettings = $paymentSettings;
        $this->stripeDisconnector = $stripeDisconnector;
    }

    private function keysToSnakeCase(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $newKey = is_string($key) ? Str::snake($key) : $key;

            $result[$newKey] = is_array($value)
                ? $this->keysToSnakeCase($value)
                : $value;
        }

        return $result;
    }

    private function keysToCamelCase(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $newKey = is_string($key) ? Str::camel($key) : $key;

            $result[$newKey] = is_array($value)
                ? $this->keysToCamelCase($value)
                : $value;
        }

        return $result;
    }

    private function formatAvailableCountries(?array $availability): ?array
    {
        if ($availability === null) {
            return null;
        }

        $result = [
            'allCountries' => (bool) ($availability['all_countries'] ?? false),
            'countries' => array_values($availability['countries'] ?? []),
        ];
        return $result;
    }

    private function getStoreId(): int
    {
        // Store ID = stores.legacy_store_id of the X-Store-Hash store.
        $storeId = app(\App\Services\StoreIdentity::class)->storeIdForRequest(request());

        if (!$storeId) {
            abort(response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.',
            ], 400));
        }

        return (int) $storeId;
    }

    private function generateStripeAuthorizationUrls(int $storeId, string $currency): array
    {
        $store = DB::connection('central')
            ->table('stores')
            ->where('legacy_store_id', $storeId)
            ->where('provisioning_status', 'active')
            ->first();

        if (!$store) {
            return [];
        }

        $connectUrls = [];

        foreach (['sandbox', 'live'] as $environment) {
            $environmentConfig = config(
                "services.stripe.connect.{$environment}"
            );

            $clientId = $environmentConfig['client_id'] ?? null;
            $redirectUri = $environmentConfig['redirect_uri'] ?? null;

            // Skip environments that are not configured.
            if (empty($clientId) || empty($redirectUri)) {
                continue;
            }

            $state = Str::random(64);

            Cache::put(
                'stripe_connect_state:' . hash('sha256', $state),
                [
                    'store_hash' => $store->store_hash,
                    'environment' => $environment,
                    'currency' => strtoupper($currency),
                    'created_at' => now()->timestamp,
                ],
                now()->addMinutes(10)
            );

            $params = [
                'response_type' => 'code',
                'client_id' => $clientId,
                'scope' => 'read_write',
                'redirect_uri' => $redirectUri,
                'state' => $state,
            ];

            if (!empty($store->name)) {
                $params['stripe_user[business_name]'] = $store->name;
            }

            if (!empty($store->base_url)) {
                $params['stripe_user[url]'] = $store->base_url;
            }

            $connectUrls[$environment] =
                'https://connect.stripe.com/oauth/authorize?' .
                http_build_query($params);
        }

        return $connectUrls;
    }


    // private function formatMethod($method): array
    // {
    //     return [
    //         'id' => $method->id,
    //         'storeId' => $method->store_id,
    //         'methodCode' => $method->method_code,
    //         'category' => $method->category,
    //         'displayName' => $method->display_name,
    //         'isEnabled' => (bool) $method->is_enabled,
    //         'isConfigured' => (bool) $method->is_configured,
    //         'availableCountries' => $method->available_countries,
    //         'availableCurrencies' => $method->available_currencies,
    //         'configuration' => $this->keysToCamelCase(
    //             $method->configuration ?? []
    //         ),
    //         'hasCredentials' => !empty($method->credentials),
    //         'createdAt' => $method->created_at,
    //         'updatedAt' => $method->updated_at,
    //     ];
    // }

    
    // private function formatMethod($method): array
    // {
    //     return [
    //         'id' => $method->id,
    //         'storeId' => $method->store_id,
    //         'methodCode' => $method->method_code,
    //         'category' => $method->category,
    //         'displayName' => $method->display_name,
    //         'isEnabled' => (bool) $method->is_enabled,
    //         'isConfigured' => (bool) $method->is_configured,
    //         'availableCountries' => $method->available_countries,
    //         'availableCurrencies' => $method->available_currencies,
    //         'configuration' => $this->keysToCamelCase(
    //             $method->configuration ?? []
    //         ),
    //         'hasCredentials' => !empty($method->credentials),
    //         'createdAt' => $method->created_at,
    //         'updatedAt' => $method->updated_at,
    //     ];
    // }


    private function formatMethod($method, ?string $currency = null): array
    {
        // A Stripe connection saved while Stripe could not be read activates
        // once its account is verified (throttled, read-only); show the
        // result in this response.
        if ($method->method_code === 'stripe' && $currency !== null
            && app(\App\Services\StripeConnectAccountResolver::class)
                ->verifyAwaitingActivation((int) $method->store_id, strtoupper($currency))) {
            $method->refresh();
        }

        // Stripe: the same resolution as GET /payment-settings/stripe/
        // configuration (defaults + stored settings, the currency's
        // connection, test mode from that connection).
        $stripeDashboard = $method->method_code === 'stripe'
            ? $this->paymentSettings->stripeDashboardSettings($method, $currency)
            : null;
        $effective = $stripeDashboard['effective'] ?? $this->paymentSettings->getEffectiveSettings(
            $method,
            $currency
        );
        $configuration = $stripeDashboard['configuration'] ?? $effective['configuration'];

        $result = [
            'id' => $method->id,
            'storeId' => $method->store_id,
            'methodCode' => $method->method_code,
            'category' => $method->category,
            'displayName' => $method->display_name,
            'isEnabled' => $effective['isEnabled'],
            'isConfigured' => $effective['isConfigured'],
            'availableCountries' => $this->formatAvailableCountries(
                $effective['availableCountries']
            ),
            'availableCurrencies' => $method->available_currencies,
            'configuration' => $this->keysToCamelCase($configuration),
            'hasCredentials' => !empty($method->credentials),
            'createdAt' => $method->created_at,
            'updatedAt' => $method->updated_at,
        ];
        if ($method->method_code === 'stripe') {
            $connection = $stripeDashboard['connection'];
            $connectionError = $stripeDashboard['connectionError'];
            $result['hasCredentials'] = (bool) ($connection['isConnected'] ?? false)
                && !empty($connection['credentials']['access_token'] ?? null);
            if ($currency !== null) {
                $result['connection'] = [
                    'currency' => strtoupper($currency),
                    'connected' => (bool) ($connection['isConnected'] ?? false),
                    'accountId' => $connection['stripeAccountId'] ?? null,
                    'connectionType' => $connection['connectionType'] ?? null,
                    'livemode' => $connection['livemode'] ?? null,
                    'error' => $connectionError,
                ];
            }
        }
        if ($method->method_code === 'stripe') {
            // What the storefront actually does for this currency, computed by
            // the storefront's own resolution, with the reason when Stripe is
            // not offered (e.g. account_unverified).
            $result['storefrontAvailability'] = app(\App\Http\Controllers\api\Web\StorefrontPaymentMethodController::class)
                ->stripeStorefrontStatus(request(), (int) $method->store_id, $currency !== null ? strtoupper($currency) : null);
        }
        if (in_array($method->method_code, ['apple_pay', 'google_pay'], true)) {
            // Wallets run on the currency's Stripe account: their state is
            // Stripe's for this currency (as the wallet providers listing
            // and GET stripe/configuration), not the wallet row's own flags.
            $result = array_replace(
                $result,
                $this->paymentSettings->walletDashboardStatus((int) $method->store_id, $method->method_code, $currency)
            );
        }
        return $result;
    }

    
    private function validationErrorResponse($validator)
    {
        $errors = [];

        foreach ($validator->errors()->messages() as $field => $messages) {
            $camelField = implode('.', array_map(
                fn ($part) => ctype_digit((string) $part)
                    ? $part
                    : Str::camel($part),
                explode('.', $field)
            ));

            $errors[$camelField] = $messages;
        }

        return response()->json([
            'status' => false,
            'message' => 'Validation failed.',
            'errors' => $errors,
        ], 422);
    }

    /**
     * GET /payment-settings
     * All methods, grouped by category.
     */
    // public function index()
    // {
    //     try {
    //         $groups = $this->paymentSettings->getGroupedMethods(
    //             $this->getStoreId()
    //         );

    //         $data = [];

    //         foreach ($groups as $category => $methods) {
    //             $data[$category] = $methods
    //                 ->map(fn ($method) => $this->formatMethod($method))
    //                 ->values();
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Payment methods retrieved successfully.',
    //             'data' => $data,
    //         ]);
    //     } catch (Throwable $e) {
    //         report($e);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to retrieve payment methods.',
    //         ], 500);
    //     }
    // }

    
    
/**
 * GET /payment-settings
 * Payment methods grouped by category and filtered by currency.
 */
    public function index(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'currency' => [
                'nullable',
                'string',
                'size:3',
                'alpha',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $storeId = $this->getStoreId();

            $currency = $request->query('currency');

            $currency = $currency !== null
                ? strtoupper(trim($currency))
                : null;

            $groups = $this->paymentSettings->getGroupedMethods(
                $storeId,
                $currency
            );

            $data = [];

            foreach ($groups as $category => $methods) {
                $data[$category] = $methods
                    ->map(fn ($method) => $this->formatMethod($method, $currency))
                    ->values()
                    ->all();
            }

            // Add actual Stripe OAuth URLs when Stripe is not configured.
            if (isset($data['online'])) {
                foreach ($data['online'] as $index => $method) {
                    $connectCurrency = $currency
                        ?: app(\App\Services\StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
                    if (
                        $method['methodCode'] === 'stripe' &&
                        !$method['isConfigured'] &&
                        (!$currency || empty($method['connection']['connected'])) &&
                        $connectCurrency !== null
                    ) {
                        $data['online'][$index]['connectUrls'] =
                            $this->generateStripeAuthorizationUrls($storeId, $connectCurrency);

                        break;
                    }
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment methods retrieved successfully.',
                'data' => $data,
            ]);

        } catch (Throwable $e) {
            report($e);
            \Illuminate\Support\Facades\Log::error('Payment methods listing failed.', [
                'store_id' => $storeId ?? null,
                'currency' => $currency ?? null,
                'exception_type' => get_class($e),
                'message' => $e->getMessage(),
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve payment methods.',
            ], 500);
        }
    }

    /**
     * GET /payment-settings/catalog
     * Static setup definitions; not a statement of live availability.
     */
    public function catalog()
    {
        try {
            return response()->json([
                'status' => true,
                'message' => 'Payment catalog retrieved successfully.',
                'data' => $this->paymentSettings->getDashboardCatalog(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve payment catalog.',
            ], 500);
        }
    }

    /**
     * GET /payment-settings/{methodCode}/setup
     */
    public function setup(string $methodCode)
    {
        $definition = $this->paymentSettings->isExcludedMethod($methodCode)
            ? null
            : $this->paymentSettings->getCatalogMethod($methodCode);

        if (!$definition) {
            return response()->json([
                'status' => false,
                'message' => 'Payment method setup not found.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'message' => 'Payment method setup retrieved successfully.',
            'data' => $definition,
        ]);
    }

    /**
     * GET /payment-settings/{methodCode}/providers
     */
    /**
     * GET /payment-settings/{methodCode}/providers?currency=PKR
     *
     * Wallet providers for one currency (default: the store's default
     * currency), resolved as GET /payment-settings/stripe/configuration.
     */
    public function providers(Request $request, string $methodCode)
    {
        $validator = $this->walletCurrencyValidator($request);
        if ($validator->fails()) {
            return $this->validationErrorResponse($validator);
        }

        try {
            $providers = $this->paymentSettings->getWalletProviders(
                $this->getStoreId(),
                $methodCode,
                $this->walletCurrency($request)
            );

            return response()->json([
                'status' => true,
                'message' => 'Wallet providers retrieved successfully.',
                'data' => $providers,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 404);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve wallet providers.',
            ], 500);
        }
    }

    /**
     * GET /payment-settings/{methodCode}
     */
    public function show(Request $request, string $methodCode)
    {
        $validated = Validator::make($request->query(), [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);

        if ($validated->fails()) {
            return $this->validationErrorResponse($validated);
        }

        $currency = $request->query('currency');
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;

        try {
            $method = $this->dashboardMethod(
                $this->getStoreId(),
                $methodCode
            );

            if (!$method) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment method not found.',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment method retrieved successfully.',
                'data' => $this->formatMethod($method, $currency),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve payment method.',
            ], 500);
        }
    }

    /**
     * POST /payment-settings/{methodCode}
     */
    // public function save(Request $request, string $methodCode)
    // {
    //     $storeId = $this->getStoreId();

    //     $method = $this->paymentSettings->getMethod(
    //         $storeId,
    //         $methodCode
    //     );

    //     if (!$method) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Payment method not found.',
    //         ], 404);
    //     }

    //     $normalizedData = $this->keysToSnakeCase($request->all());

    //     $validator = Validator::make($normalizedData, [
    //         'display_name' => 'sometimes|required|string|max:150',

    //         // Supports:
    //         // { "allCountries": true, "countries": [] }
    //         'available_countries' => 'sometimes|nullable|array',
    //         'available_countries.all_countries' => 'sometimes|boolean',
    //         'available_countries.countries' => 'sometimes|array',
    //         'available_countries.countries.*' => [
    //             'string',
    //             'size:2',
    //             'alpha',
    //         ],

    //         'configuration' => 'sometimes|nullable|array',

    //         'credentials' => 'sometimes|nullable|array',
    //         'credentials.*' => 'nullable|string|max:10000',
    //     ]);

    //     if ($validator->fails()) {
    //         return $this->validationErrorResponse($validator);
    //     }

    //     try {
    //         $saved = $this->paymentSettings->saveConfiguration(
    //             $storeId,
    //             $methodCode,
    //             $validator->validated()
    //         );

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Payment configuration saved successfully.',
    //             'data' => $this->formatMethod($saved),
    //         ]);
    //     } catch (Throwable $e) {
    //         report($e);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to save payment configuration.',
    //         ], 500);
    //     }
    // }

    
    /**
 * POST /payment-settings/{methodCode}
 */
    public function save(Request $request, string $methodCode)
    {
        $storeId = $this->getStoreId();

        $method = $this->dashboardMethod(
            $storeId,
            $methodCode
        );

        if (!$method) {
            return response()->json([
                'status' => false,
                'message' => 'Payment method not found.',
            ], 404);
        }

        $normalizedData = $this->keysToSnakeCase($request->all());
        $currencySpecific = !empty($normalizedData['currency']);

        $validator = Validator::make($normalizedData, [
            'currency' => 'sometimes|nullable|string|size:3|alpha',
            'display_name' => 'sometimes|required|string|max:150',

            // Existing country settings
            'available_countries' => $currencySpecific
                ? 'sometimes|array'
                : 'sometimes|nullable|array',
            'available_countries.all_countries' => $currencySpecific
                ? 'required_with:available_countries|boolean'
                : 'sometimes|boolean',
            'available_countries.countries' => $currencySpecific
                ? 'required_if:available_countries.all_countries,false|array'
                : 'sometimes|array',
            'available_countries.countries.*' => [
                'string',
                'size:2',
                'alpha',
            ],

            // Supported currencies: USD, PKR, EUR, GBP, etc.
            'available_currencies' => 'sometimes|nullable|array',
            'available_currencies.*' => [
                'string',
                'size:3',
                'alpha',
            ],

            'configuration' => 'sometimes|nullable|array',

            'credentials' => 'sometimes|nullable|array',
            'credentials.*' => 'nullable|string|max:10000',
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($validator);
        }

        try {
            $validated = $validator->validated();
            $currency = $validated['currency'] ?? null;
            unset($validated['currency']);

            if ($currency !== null) {
                if (array_key_exists('credentials', $validated)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Provider credentials are store-level and cannot be changed in a currency-specific update.',
                        'errors' => [
                            'credentials' => ['Use the existing store-level credential configuration operation.'],
                        ],
                    ], 422);
                }

                if (!array_key_exists('configuration', $validated)
                    || !is_array($validated['configuration'])) {
                    return response()->json([
                        'status' => false,
                        'message' => 'A configuration object is required for a currency-specific update.',
                        'errors' => [
                            'configuration' => ['The configuration field is required when currency is provided.'],
                        ],
                    ], 422);
                }

                $currency = strtoupper(trim($currency));
                $availableCountries = $validated['available_countries'] ?? null;

                if ($availableCountries !== null) {
                    $allCountries = (bool) $availableCountries['all_countries'];
                    $availableCountries = [
                        'all_countries' => $allCountries,
                        'countries' => $allCountries
                            ? []
                            : array_values($availableCountries['countries']),
                    ];
                }

                $saved = $this->paymentSettings->saveCurrencyConfiguration(
                    $storeId,
                    $methodCode,
                    $currency,
                    $validated['configuration'],
                    $availableCountries,
                    $validated['display_name'] ?? null
                );
            } else {
                $saved = $this->paymentSettings->saveConfiguration(
                    $storeId,
                    $methodCode,
                    $validated
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Payment configuration saved successfully.',
                'data' => $this->formatMethod($saved, $currency),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to save payment configuration.',
            ], 500);
        }
    }

    /**
     * PATCH /payment-settings/{methodCode}/enable
     */
    public function enable(Request $request, string $methodCode)
    {
        $validated = Validator::make($request->all(), [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);

        if ($validated->fails()) {
            return $this->validationErrorResponse($validated);
        }

        $currency = $request->input('currency');
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;

        if ($this->paymentSettings->isExcludedMethod($methodCode)) {
            return response()->json([
                'status' => false,
                'message' => 'Payment method not found.',
            ], 404);
        }

        if ($this->isWallet($methodCode)) {
            return $this->switchWallet($methodCode, $currency, true);
        }

        try {
            $method = $currency !== null
                ? $this->paymentSettings->enableCurrency(
                    $this->getStoreId(),
                    $methodCode,
                    $currency
                )
                : $this->paymentSettings->enableMethod(
                    $this->getStoreId(),
                    $methodCode
                );

            return response()->json([
                'status' => true,
                'message' => 'Payment method enabled successfully.',
                'data' => $this->formatMethod($method, $currency),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to enable payment method.',
            ], 500);
        }
    }

    /**
     * PATCH /payment-settings/{methodCode}/disable
     */
    // public function disable(string $methodCode)
    // {
    //     try {
    //         $method = $this->paymentSettings->disableMethod(
    //             $this->getStoreId(),
    //             $methodCode
    //         );

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Payment method disabled successfully.',
    //             'data' => $this->formatMethod($method),
    //         ]);
    //     } catch (RuntimeException $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage(),
    //         ], 404);
    //     } catch (Throwable $e) {
    //         report($e);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to disable payment method.',
    //         ], 500);
    //     }
    // }

    
    public function disable(Request $request, string $methodCode)
    {
        $validated = Validator::make($request->all(), [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);

        if ($validated->fails()) {
            return $this->validationErrorResponse($validated);
        }

        $currency = $request->input('currency');
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;

        if ($this->isWallet($methodCode)) {
            return $this->switchWallet($methodCode, $currency, false);
        }

        try {
            $storeId = $this->getStoreId();

            $method = $this->dashboardMethod(
                $storeId,
                $methodCode
            );

            if (!$method) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment method not found.',
                ], 404);
            }

            if ($methodCode === 'stripe' && $method->category !== 'online') {
                throw new RuntimeException(
                    'Stripe must be configured as an online payment method.'
                );
            }

            // One lifecycle for every method: removes the active
            // configuration, credentials and provider connections in scope
            // (this currency, or the whole method).
            $method = app(\App\Services\PaymentMethodLifecycleService::class)
                ->disable($storeId, $methodCode, $currency);

            return response()->json([
                'status' => true,
                'message' => 'Payment method disabled successfully.',
                'data' => $this->formatMethod($method, $currency),
            ]);

        } catch (RuntimeException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);

        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to disable payment method.',
            ], 500);
        }
    }

    private function isWallet(string $methodCode): bool
    {
        return in_array($methodCode, ['apple_pay', 'google_pay'], true);
    }

    /**
     * PATCH /payment-settings/{apple_pay|google_pay}/enable|disable.
     *
     * A wallet's on/off preference is its currency's Stripe setting
     * (currencySettings.{CUR}.payment_methods.apple_pay / google_pay), the
     * one PUT stripe/configuration and the wallet provider endpoints save
     * and the storefront reads. These endpoints save that same setting
     * through the Stripe provider (enableWalletProvider() /
     * disableWalletProvider(): this currency only, default the store's
     * default currency; enabling needs a connected, eligible account).
     * The wallet's own row is not changed, and Stripe is never
     * disconnected. The response is the wallet's entry of
     * GET /payment-settings for that currency, read after the save.
     */
    private function switchWallet(string $methodCode, ?string $currency, bool $enable)
    {
        $action = $enable ? 'enable' : 'disable';

        try {
            $storeId = $this->getStoreId();
            $method = $this->dashboardMethod($storeId, $methodCode);
            if (!$method) {
                return response()->json([
                    'status' => false,
                    'message' => 'Payment method not found.',
                ], 404);
            }

            $provider = $enable
                ? $this->paymentSettings->enableWalletProvider($storeId, $methodCode, 'stripe', $currency)
                : $this->paymentSettings->disableWalletProvider($storeId, $methodCode, 'stripe', $currency);

            return response()->json([
                'status' => true,
                'message' => 'Payment method ' . $action . 'd successfully.',
                'data' => $this->formatMethod($method->fresh(), $provider['currency'] ?? $currency),
            ]);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to ' . $action . ' payment method.',
            ], 500);
        }
    }

    /**
     * A method shown in the dashboard: methods excluded from the defaults
     * (config payment_methods.excludedDefaults, e.g. PayPal) are not, even
     * where a merchant-configured row was kept.
     */
    private function dashboardMethod(int $storeId, string $methodCode)
    {
        return $this->paymentSettings->isExcludedMethod($methodCode)
            ? null
            : $this->paymentSettings->getMethod($storeId, $methodCode);
    }

    /** The optional ?currency (query or body) of the wallet provider endpoints. */
    private function walletCurrencyValidator(Request $request)
    {
        return Validator::make(
            ['currency' => $request->query('currency', $request->input('currency'))],
            ['currency' => ['nullable', 'string', 'size:3', 'alpha']]
        );
    }

    private function walletCurrency(Request $request): ?string
    {
        $currency = $request->query('currency', $request->input('currency'));

        return is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : null;
    }

    /**
     * PATCH /payment-settings/{methodCode}/providers/{providerCode}/enable?currency=PKR
     *
     * Checked for the given currency (default: the store's default
     * currency) with the same resolution as the provider listing.
     */
    public function enableProvider(
        Request $request,
        string $methodCode,
        string $providerCode
    ) {
        $validator = $this->walletCurrencyValidator($request);
        if ($validator->fails()) {
            return $this->validationErrorResponse($validator);
        }

        try {
            $provider = $this->paymentSettings->enableWalletProvider(
                $this->getStoreId(),
                $methodCode,
                $providerCode,
                $this->walletCurrency($request)
            );

            return response()->json([
                'status' => true,
                'message' => 'Wallet provider enabled successfully.',
                // methodCode, then the provider's state for the currency
                // (as GET /payment-settings/{methodCode}/providers).
                'data' => $provider,
            ]);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to enable wallet provider.',
            ], 500);
        }
    }

    /**
     * PATCH /payment-settings/{methodCode}/providers/{providerCode}/disable?currency=PKR
     *
     * Turns the wallet off for that currency only (default: the store's
     * default currency), in its Stripe settings.
     */
    public function disableProvider(
        Request $request,
        string $methodCode,
        string $providerCode
    ) {
        $validator = $this->walletCurrencyValidator($request);
        if ($validator->fails()) {
            return $this->validationErrorResponse($validator);
        }

        try {
            $provider = $this->paymentSettings->disableWalletProvider(
                $this->getStoreId(),
                $methodCode,
                $providerCode,
                $this->walletCurrency($request)
            );

            return response()->json([
                'status' => true,
                'message' => 'Wallet provider disabled successfully.',
                'data' => $provider,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (RuntimeException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 404);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => false,
                'message' => 'Unable to disable wallet provider.',
            ], 500);
        }
    }
}
