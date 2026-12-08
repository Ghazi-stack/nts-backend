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
        // A connection saved while Stripe could not be read activates once
        // its account is verified (throttled, read-only).
        if ($currency !== null
            && app(\App\Services\StripeConnectAccountResolver::class)->verifyAwaitingActivation($storeId, $currency)) {
            $method->refresh();
        }
        // One resolution for this endpoint and GET /payment-settings
        // (PaymentSettingsService::stripeDashboardSettings), so both always
        // show the same configuration, connection and test mode.
        $dashboard = app(\App\Services\PaymentSettingsService::class)->stripeDashboardSettings($method, $currency);
        // GET, and PUT once its save is committed (PUT answers through this
        // method): a full eligibility check of this currency's connected
        // account from Stripe (account capabilities, payment method domain,
        // Payment Method Configuration), in the connection's own environment,
        // before this response is built, so it never shows a stale result.
        // Read-only: the merchant's settings are never changed; a part Stripe
        // could not read keeps its last verified result. Once per account per
        // request, under the refresher's lock (StripeWalletEligibilityRefresher).
        $refreshed = app(\App\Services\StripeWalletEligibilityRefresher::class)->refreshForDashboard(
            $storeId,
            $dashboard['connectionCurrency'],
            $dashboard['connection']
        );
        if ($refreshed) {
            // The recorded status (and a currency it activated) changed.
            $method->refresh();
            $dashboard = app(\App\Services\PaymentSettingsService::class)->stripeDashboardSettings($method, $currency);
        }
        $effective = $dashboard['effective'];
        $configuration = $dashboard['configuration'];
        $connection = $dashboard['connection'];
        $credentials = $connection['credentials'] ?? [];

        $resolvedSettings = app(
            \App\Services\PaymentSettingsService::class
        )->getResolvedStripeSettings($storeId, $currency);
        // Settings that are stored but have no effect on payments.
        $unsupportedSettings = [];
        if (!($resolvedSettings['effective']['adaptivePricing'] ?? false)) {
            $unsupportedSettings['adaptivePricingEnabled'] = match ($resolvedSettings['effective']['adaptivePricingUnavailableReason'] ?? null) {
                'requires_authorize_capture' => 'Stripe Adaptive Pricing needs automatic capture. With transactionType authorize_only (manual capture) it is not applied; capture stays manual.',
                default => 'Stripe Adaptive Pricing applies only to Stripe Checkout Sessions with automatic capture (transactionType authorize_capture). The PaymentIntent checkout never applies it.',
            };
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
                'unsupportedSettings' => $unsupportedSettings,
                'resolvedSettings' => $resolvedSettings,
                'storefrontAvailability' => app(\App\Http\Controllers\api\Web\StorefrontPaymentMethodController::class)
                    ->stripeStorefrontStatus($request, $storeId, $currency),
                'connection' => [
                    'connected' => (bool) ($connection['isConnected'] ?? false),
                    'accountId' => $connection['stripeAccountId'] ?? null,
                    'livemode' => $connection['livemode'] ?? ($credentials['livemode'] ?? null),
                    'currency' => $currency,
                    'connectionType' => $connection['connectionType'] ?? null,
                    'error' => $dashboard['connectionError'],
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
                'array:transactionType,testMode,statementDescriptor,createCustomerOnPaymentAttempt,sendReceiptEmail,sortPaymentMethodsFirst,stripeLinkEnabled,adaptivePricingEnabled,savedCardsEnabled,paymentMethods,paymentMethodConfigurationId',
            ],
            'configuration.paymentMethods' => [
                'sometimes',
                'array:card,applePay,googlePay,link',
            ],

            'configuration.transactionType' =>
                'sometimes|in:authorize_capture,authorize_only',

            'configuration.testMode' => 'sometimes|boolean',

            // Sent as statement_descriptor_suffix (card payments). Stripe:
            // at most 22 characters, at least one letter, none of < > \ ' " *.
            'configuration.statementDescriptor' => [
                'sometimes', 'nullable', 'string', 'max:22',
                'regex:/[A-Za-z]/',
                'not_regex:/[<>\\\\\'"*]/',
            ],

            'configuration.createCustomerOnPaymentAttempt' =>
                'sometimes|boolean',

            'configuration.sendReceiptEmail' => 'sometimes|boolean',

            'configuration.sortPaymentMethodsFirst' =>
                'sometimes|boolean',

            'configuration.stripeLinkEnabled' => 'sometimes|boolean',

            // Applied only to Checkout Sessions with automatic capture: see
            // resolvedSettings.effective and unsupportedSettings.
            'configuration.adaptivePricingEnabled' =>
                'sometimes|boolean',

            'configuration.paymentMethodConfigurationId' => [
                'sometimes', 'nullable', 'string', 'max:255', 'regex:/^pmc_[A-Za-z0-9]+$/',
            ],

            'configuration.savedCardsEnabled' => 'sometimes|boolean',

            'configuration.paymentMethods' =>
                'sometimes|array:card,applePay,googlePay,link',

            'configuration.paymentMethods.card' => 'sometimes|boolean',
            'configuration.paymentMethods.applePay' => 'sometimes|boolean',
            'configuration.paymentMethods.googlePay' => 'sometimes|boolean',
            'configuration.paymentMethods.link' => 'sometimes|boolean',
        ]);

        $validator->setCustomMessages([
            'configuration.statementDescriptor.regex' => 'The statement descriptor must contain at least one letter.',
            'configuration.statementDescriptor.not_regex' => 'The statement descriptor cannot contain < > \\ \' " or *.',
            'configuration.paymentMethodConfigurationId.regex' => 'The payment method configuration ID must look like pmc_....',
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
            'paymentMethodConfigurationId' => 'payment_method_configuration_id',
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

        // Platform mode: the environment is the platform key pair's own mode.
        if (array_key_exists('testMode', $input)
            && !\App\Services\StripeConnectAccountResolver::connectEnabled()) {
            $platform = \App\Services\StripePlatformKeys::legacy();
            if ($platform['environment'] !== null
                && (bool) $input['testMode'] === ($platform['environment'] === 'live')) {
                return response()->json([
                    'status' => false,
                    'message' => 'Stripe test mode must match the platform Stripe account environment.',
                    'errors' => [
                        'configuration.testMode' => ['Choose the environment of the platform Stripe keys.'],
                    ],
                ], 422);
            }
        }

        if (!empty($input['paymentMethodConfigurationId'])) {
            $pmcError = $this->paymentMethodConfigurationError(
                $request,
                (string) $input['paymentMethodConfigurationId'],
                $currency
            );
            if ($pmcError !== null) {
                return response()->json([
                    'status' => false,
                    'message' => $pmcError,
                    'errors' => ['configuration.paymentMethodConfigurationId' => [$pmcError]],
                ], 422);
            }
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
            // The check runs before this response (showConfiguration), not
            // again after it.
            \App\Services\StripeWalletEligibilityRefresher::checkFollowsInThisRequest();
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

    /**
     * A Payment Method Configuration belongs to one Stripe account, so it
     * is read from the account this currency is charged on (the connected
     * account, or the platform in platform mode / sandbox fallback). Null
     * when it exists and is active; otherwise the reason.
     */
    private function paymentMethodConfigurationError(Request $request, string $id, ?string $currency): ?string
    {
        $connect = \App\Services\StripeConnectAccountResolver::connectEnabled();
        if ($connect && $currency === null) {
            return 'Select a currency: a payment method configuration belongs to that currency\'s Stripe account.';
        }

        try {
            $options = app(\App\Services\StripeConnectAccountResolver::class)
                ->optionsForRequest($request, false, $currency);
            $pmc = \Stripe\PaymentMethodConfiguration::retrieve($id, $options);
        } catch (\App\Exceptions\StripeAccountUnavailableException) {
            return 'Connect a Stripe account that can take payments for this currency first.';
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            return ($e->getError()->code ?? null) === 'resource_missing'
                ? 'This payment method configuration does not exist on the Stripe account for this currency.'
                : 'Stripe rejected this payment method configuration.';
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Stripe payment method configuration could not be verified.', [
                'currency' => $currency,
                'exception_type' => get_class($e),
            ]);

            return 'The payment method configuration could not be verified with Stripe. Try again.';
        }

        if (!($pmc->active ?? false)) {
            return 'This payment method configuration is not active in Stripe.';
        }

        return null;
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

        $requiredEvents = array_values(config('stripe_payment.initial_webhook_events', []));

        $data = collect(config('stripe_payment.environments', ['test', 'live']))
            ->map(function ($environment) use ($endpoints, $requiredEvents) {
                $endpoint = $endpoints->firstWhere(
                    'environment',
                    $environment
                );
                $notificationUrl = $this->webhookNotificationUrl($environment);

                return [
                    'environment' => $environment,
                    // The URL to register in Stripe for this store and
                    // environment, and the events this backend processes.
                    'notificationUrl' => $notificationUrl,
                    'requiredEvents' => $requiredEvents,
                    'missingEvents' => array_values(array_diff($requiredEvents, $endpoint?->enabled_events ?? [])),
                    'endpointUrlMatches' => $endpoint?->endpoint_url !== null
                        && $notificationUrl !== null
                        && rtrim((string) $endpoint->endpoint_url, '/') === $notificationUrl,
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
            // Defaults to this store's notification URL.
            'endpointUrl' => 'nullable|url|max:2048',
            // Stripe endpoint signing secrets always start with whsec_.
            'signingSecret' => 'nullable|string|max:500|starts_with:whsec_',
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

                $endpoint->endpoint_url = $validated['endpointUrl']
                    ?? $this->webhookNotificationUrl($environment);

                $endpoint->enabled_events =
                    array_values(array_unique($validated['enabledEvents']));

                if (!empty($validated['signingSecret'])) {
                    $endpoint->signing_secret =
                        $validated['signingSecret'];
                }

                if (array_key_exists('isEnabled', $validated)) {
                    $endpoint->is_enabled = $validated['isEnabled'];
                }

                // Saving a secret is not proof that Stripe verified it: it is
                // verified by the next event signed with it (handleWebhook).
                if (!empty($validated['signingSecret'])) {
                    $endpoint->is_verified = false;
                }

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
                'notificationUrl' => $this->webhookNotificationUrl($environment),
            ],
        ]);
    }

    /** POST /api/stripe/webhook/{storeHash}/{test|live} for this store. */
    private function webhookNotificationUrl(string $environment): ?string
    {
        $storeHash = function_exists('current_store_hash') ? current_store_hash() : null;
        if (!is_string($storeHash) || preg_match('/^store-[a-z0-9]{12}$/', $storeHash) !== 1) {
            return null;
        }

        return url("/api/stripe/webhook/{$storeHash}/{$environment}");
    }
}
