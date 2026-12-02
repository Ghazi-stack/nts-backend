<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\StorePaymentMethod;
use App\Models\StoreStripeWebhookEndpoint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Illuminate\Support\Str;

class StripePaymentSettingsController extends Controller
{

    private function toCamelCase(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $result[Str::camel($key)] = is_array($value)
                ? $this->toCamelCase($value)
                : $value;
        }

        return $result;
    }
    private function storeId(): int
    {
        // Store ID = stores.legacy_store_id of the X-Store-Hash store.
        $storeId = (int) app(\App\Services\StoreIdentity::class)->storeIdForRequest(request());

        if (!$storeId) {
            abort(response()->json([
                'status' => false,
                'message' => 'Store not selected.',
            ], 400));
        }

        return $storeId;
    }

    private function stripeMethod(int $storeId): StorePaymentMethod
    {
        return StorePaymentMethod::forStore($storeId)
            ->where('method_code', 'stripe')
            ->firstOrFail();
    }

    private function defaultConfiguration(): array
    {
        return config('stripe_payment.defaults', []);
    }

    /**
     * GET Stripe settings.
     */
    public function showConfiguration(Request $request)
    {
        $currencyValidator = Validator::make($request->query(), [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);

        if ($currencyValidator->fails()) {
            throw new ValidationException($currencyValidator);
        }

        $storeId = $this->storeId();
        $currency = $request->query('currency');
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $method = $this->stripeMethod($storeId);
        $paymentSettings = app(\App\Services\PaymentSettingsService::class);
        $effective = $paymentSettings->getEffectiveSettings($method, $currency);

        $configuration = array_replace_recursive(
            $this->defaultConfiguration(),
            $effective['configuration']
        );
        $connectionCurrency = $currency
            ?? app(\App\Services\StripeCurrencyConnectionResolver::class)->defaultCurrency($storeId);
        try {
            $connection = $connectionCurrency !== null
                ? app(\App\Services\StripeCurrencyConnectionResolver::class)->resolve($storeId, $connectionCurrency)
                : null;
        } catch (\RuntimeException) {
            // Inconsistent tenant/central records (logged by
            // getEffectiveSettings): reported as not connected.
            $connection = null;
        }
        // Only the shared resolver can identify credentials as the active
        // connection for this store/currency. Legacy credential columns may
        // remain for historical compatibility, but are not an active state
        // fallback when the resolver returns no connection.
        $credentials = $connection['credentials'] ?? [];
        if (array_key_exists('livemode', $credentials)) {
            // Stripe's shared OAuth connection is authoritative for mode.
            $configuration['test_mode'] = !(bool) $credentials['livemode'];
        }

        return response()->json([
            'status' => true,
            'data' => [
                'methodCode' => 'stripe',
                'displayName' => $method->display_name,
                'isEnabled' => $effective['isEnabled'],
                'isConfigured' => $effective['isConfigured'],
                'dynamicSettingsActive' => (bool) config(
                    'services.stripe.connect.dynamic_settings_enabled',
                    config('services.stripe.dynamic_settings_enabled', false)
                ),
                'configuration' => $this->toCamelCase($configuration),
                'resolvedSettings' => app(
                    \App\Services\PaymentSettingsService::class
                )->getResolvedStripeSettings($storeId, $currency),
                'storefrontAvailability' => app(\App\Http\Controllers\api\Web\StorefrontPaymentMethodController::class)
                    ->stripeStorefrontStatus($request, $storeId, $currency),
                'connection' => [
                    'connected' => (bool) ($connection['isConnected'] ?? false),
                    'accountId' => $connection['stripeAccountId'] ?? null,
                    'livemode' => $connection['livemode'] ?? ($credentials['livemode'] ?? null),
                    'currency' => $currency,
                    'connectionType' => $connection['connectionType'] ?? null,
                ],
            ],
        ]);
    }

    /**
     * PUT Stripe settings.
     */
    public function updateConfiguration(Request $request)
    {
        $storeId = $this->storeId();

        $validator = Validator::make($request->all(), [
            'currency' => ['sometimes', 'nullable', 'string', 'size:3', 'alpha'],
            'displayName' => ['sometimes', 'string', 'max:150'],
            'configuration' => [
                'required',
                'array:transactionType,testMode,statementDescriptor,createCustomerOnPaymentAttempt,sendReceiptEmail,sortPaymentMethodsFirst,stripeLinkEnabled,adaptivePricingEnabled,savedCardsEnabled,paymentMethods',
            ],
            'configuration.paymentMethods' => [
                'sometimes',
                'array:card,applePay,googlePay,link',
            ],

            'configuration.transactionType' =>
                'sometimes|in:authorize_capture,authorize_only',

            'configuration.testMode' => 'sometimes|boolean',

            'configuration.statementDescriptor' =>
                'sometimes|nullable|string|max:22',

            'configuration.createCustomerOnPaymentAttempt' =>
                'sometimes|boolean',

            'configuration.sendReceiptEmail' => 'sometimes|boolean',

            'configuration.sortPaymentMethodsFirst' =>
                'sometimes|boolean',

            'configuration.stripeLinkEnabled' => 'sometimes|boolean',

            'configuration.adaptivePricingEnabled' =>
                'sometimes|boolean',

            'configuration.savedCardsEnabled' => 'sometimes|boolean',

            'configuration.paymentMethods' =>
                'sometimes|array:card,applePay,googlePay,link',

            'configuration.paymentMethods.card' => 'sometimes|boolean',
            'configuration.paymentMethods.applePay' => 'sometimes|boolean',
            'configuration.paymentMethods.googlePay' => 'sometimes|boolean',
            'configuration.paymentMethods.link' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $validator->validated();
        $currency = $validated['currency'] ?? null;
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $input = $validated['configuration'];
        $method = $this->stripeMethod($storeId);

        $keyMap = [
            'transactionType' => 'transaction_type',
            'testMode' => 'test_mode',
            'statementDescriptor' => 'statement_descriptor',
            'createCustomerOnPaymentAttempt' => 'create_customer_on_payment_attempt',
            'sendReceiptEmail' => 'send_receipt_email',
            'sortPaymentMethodsFirst' => 'sort_payment_methods_first',
            'stripeLinkEnabled' => 'stripe_link_enabled',
            'adaptivePricingEnabled' => 'adaptive_pricing_enabled',
            'savedCardsEnabled' => 'saved_cards_enabled',
            'paymentMethods' => 'payment_methods',
            'applePay' => 'apple_pay',
            'googlePay' => 'google_pay',
        ];

        $normalized = $this->normalizeKeys($input, $keyMap);

        $credentials = $currency !== null
            ? (app(\App\Services\StripeCurrencyConnectionResolver::class)->resolve($storeId, $currency)['credentials'] ?? [])
            : ($method->credentials ?? []);
        if (array_key_exists('testMode', $input)
            && array_key_exists('livemode', $credentials)
            && (bool) $input['testMode'] === (bool) $credentials['livemode']) {
            return response()->json([
                'status' => false,
                'message' => 'Stripe test mode must match the connected account environment.',
                'errors' => [
                    'configuration.testMode' => ['Choose the environment used by the connected Stripe account.'],
                ],
            ], 422);
        }

        $currentConfiguration = array_replace_recursive(
            $this->defaultConfiguration(),
            app(\App\Services\PaymentSettingsService::class)
                ->getEffectiveSettings($method, $currency)['configuration']
        );
        $resultingConfiguration = array_replace_recursive(
            $currentConfiguration,
            $normalized
        );
        $resultingMethods = $resultingConfiguration['payment_methods'] ?? [];
        if (($resultingConfiguration['transaction_type'] ?? null) === 'authorize_only'
            && !($resultingMethods['card'] ?? false)
            && !($resultingMethods['apple_pay'] ?? false)
            && !($resultingMethods['google_pay'] ?? false)) {
            return response()->json([
                'status' => false,
                'message' => 'Authorize only is supported only when a card payment method is enabled.',
                'errors' => [
                    'configuration.transactionType' => ['Enable card, Apple Pay, or Google Pay before selecting authorize only.'],
                ],
            ], 422);
        }

        if ($currency !== null) {
            app(\App\Services\PaymentSettingsService::class)
                ->saveCurrencyConfiguration(
                    $storeId,
                    'stripe',
                    $currency,
                    $normalized
                );
        } else {
            $method->configuration = array_replace_recursive(
                $method->configuration ?? [],
                $normalized
            );
        }

        if (array_key_exists('displayName', $validated)) {
            $method->display_name = $validated['displayName'];
        }

        if ($currency === null || array_key_exists('displayName', $validated)) {
            $method->save();
        }

        if ($currency !== null) {
            $request->query->set('currency', $currency);
        }

        return $this->showConfiguration($request);
    }

    private function normalizeKeys(array $data, array $keyMap): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $normalizedKey = $keyMap[$key] ?? $key;

            $result[$normalizedKey] = is_array($value)
                ? $this->normalizeKeys($value, $keyMap)
                : $value;
        }

        return $result;
    }

    /**
     * GET webhook configuration.
     * Never return the signing secret.
     */
    public function showWebhook()
    {
        $storeId = $this->storeId();

        $endpoints = StoreStripeWebhookEndpoint::forStore($storeId)
            ->orderBy('environment')
            ->get();

        $data = collect(config('stripe_payment.environments', ['test', 'live']))
            ->map(function ($environment) use ($endpoints) {
                $endpoint = $endpoints->firstWhere(
                    'environment',
                    $environment
                );

                return [
                    'environment' => $environment,
                    'endpointId' => $endpoint?->stripe_endpoint_id,
                    'endpointUrl' => $endpoint?->endpoint_url,
                    'enabledEvents' => $endpoint?->enabled_events ?? [],
                    'isEnabled' => (bool) ($endpoint?->is_enabled ?? false),
                    'isVerified' => (bool) ($endpoint?->is_verified ?? false),
                    'hasSigningSecret' => !empty(
                        $endpoint?->signing_secret
                    ),
                    'lastEventAt' => $endpoint?->last_event_at,
                    'lastEventType' => $endpoint?->last_event_type,
                    'lastEventStatus' => $endpoint?->last_event_status,
                    'lastError' => $endpoint?->last_error,
                ];
            })
            ->values();

        return response()->json([
            'status' => true,
            'data' => $data,
        ]);
    }

    /**
     * PUT webhook configuration for one environment.
     *
     * The signing secret is write-only.
     */
    public function saveWebhook(Request $request, string $environment)
    {
        if (!in_array($environment, ['test', 'live'], true)) {
            return response()->json([
                'status' => false,
                'message' => 'Environment must be test or live.',
            ], 422);
        }

        $validated = $request->validate([
            'endpointId' => 'nullable|string|max:255',
            'endpointUrl' => 'required|url|max:2048',
            'signingSecret' => 'nullable|string|max:500',
            'enabledEvents' => 'required|array|min:1',
            'enabledEvents.*' => 'required|string|max:150',
            'isEnabled' => 'sometimes|boolean',
        ]);

        $allowedEvents = config(
            'stripe_payment.initial_webhook_events',
            []
        );

        $invalidEvents = array_diff(
            $validated['enabledEvents'],
            $allowedEvents
        );

        if (!empty($invalidEvents)) {
            return response()->json([
                'status' => false,
                'message' => 'One or more webhook events are not supported.',
                'invalidEvents' => array_values($invalidEvents),
            ], 422);
        }

        $storeId = $this->storeId();

        if (
            ($validated['isEnabled'] ?? false) &&
            empty($validated['signingSecret']) &&
            !StoreStripeWebhookEndpoint::forStore($storeId)
                ->where('environment', $environment)
                ->value('signing_secret')
        ) {
            return response()->json([
                'status' => false,
                'message' => 'A webhook signing secret is required before enabling this endpoint.',
            ], 422);
        }

        $endpoint = DB::connection('tenant')->transaction(
            function () use ($storeId, $environment, $validated) {
                $endpoint = StoreStripeWebhookEndpoint::forStore($storeId)
                    ->where('environment', $environment)
                    ->lockForUpdate()
                    ->first();

                if (!$endpoint) {
                    $endpoint = new StoreStripeWebhookEndpoint();
                    $endpoint->store_id = $storeId;
                    $endpoint->environment = $environment;
                }

                $endpoint->stripe_endpoint_id =
                    $validated['endpointId'] ?? null;

                $endpoint->endpoint_url = $validated['endpointUrl'];

                $endpoint->enabled_events =
                    array_values(array_unique($validated['enabledEvents']));

                if (!empty($validated['signingSecret'])) {
                    $endpoint->signing_secret =
                        $validated['signingSecret'];
                }

                if (array_key_exists('isEnabled', $validated)) {
                    $endpoint->is_enabled = $validated['isEnabled'];
                }

                // Saving a secret is not proof that Stripe verified it.
                $endpoint->is_verified = false;

                $endpoint->last_error = null;

                $endpoint->save();

                return $endpoint;
            }
        );

        return response()->json([
            'status' => true,
            'message' => 'Webhook configuration saved.',
            'data' => [
                'environment' => $endpoint->environment,
                'endpointId' => $endpoint->stripe_endpoint_id,
                'endpointUrl' => $endpoint->endpoint_url,
                'enabledEvents' => $endpoint->enabled_events,
                'isEnabled' => $endpoint->is_enabled,
                'isVerified' => $endpoint->is_verified,
                'hasSigningSecret' => !empty($endpoint->signing_secret),
            ],
        ]);
    }
}
