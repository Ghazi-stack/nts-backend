<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Services\PaymentSettingsService;
use App\Models\Currency;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Stripe;
use App\Services\StripeAccountDisconnector;
use RuntimeException;

class StripeConnectController extends Controller
{
    public function __construct(
        private TenantCredentialResolver $tenantResolver,
        private PaymentSettingsService $paymentSettings,
        private StripeAccountDisconnector $stripeDisconnector
    ) {}

    /**
     * Active central store row for the request's X-Store-Hash (resolved and
     * authorized by the dashboard middleware).
     */
    private function requestStore(Request $request): ?object
    {
        return app(\App\Services\StoreIdentity::class)->storeForRequest($request);
    }

    /**
     * Store ID (stores.legacy_store_id) for the request's X-Store-Hash.
     * Central stores.id is never used as a store ID.
     */
    private function requestStoreId(Request $request): ?int
    {
        return app(\App\Services\StoreIdentity::class)->storeIdForRequest($request);
    }

    /**
     * Start Standard Stripe OAuth connection.
     */
    // public function connect(Request $request)
    // {
    //     $storeId = current_store_id();

    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected.',
    //         ], 400);
    //     }

    //     $store = DB::connection('central')
    //         ->table('stores')
    //         ->where('legacy_store_id', $storeId)
    //         ->where('provisioning_status', 'active')
    //         ->first();

    //     if (!$store) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Active store not found.',
    //         ], 404);
    //     }

    //     $clientId = config('services.stripe.connect.client_id');
    //     $redirectUri = config('services.stripe.connect.redirect_uri');

    //     if (!$clientId || !$redirectUri) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Stripe Connect is not configured.',
    //         ], 500);
    //     }

    //     $state = Str::random(64);

    //     Cache::put(
    //         'stripe_connect_state:' . hash('sha256', $state),
    //         [
    //             'store_hash' => $store->store_hash,
    //             'created_at' => now()->timestamp,
    //         ],
    //         now()->addMinutes(10)
    //     );

    //     $stripeUser = [];

    //     if (!empty($store->name)) {
    //         $stripeUser['business_name'] = $store->name;
    //     }

    //     if (!empty($store->base_url)) {
    //         $stripeUser['url'] = $store->base_url;
    //     }

    //     $params = [
    //         'client_id' => $clientId,
    //         'response_type' => 'code',
    //         'scope' => 'read_write',
    //         'redirect_uri' => $redirectUri,
    //         'state' => $state,
    //     ];

    //     if (!empty($stripeUser)) {
    //         $params['stripe_user'] = $stripeUser;
    //     }

    //     $authorizationUrl = 'https://connect.stripe.com/oauth/authorize?'
    //         . http_build_query($params);

    //     return response()->json([
    //         'status' => true,
    //         'authorization_url' => $authorizationUrl,
    //     ]);
    // }

    

    /**
     * Start Standard Stripe OAuth connection.
     */
    public function connect(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make(
            $request->all(),
            [
                'environment' => [
                    'required',
                    'string',
                    'in:sandbox,live',
                ],
                'currency' => ['sometimes', 'string', 'size:3', 'alpha'],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid Stripe environment.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $storeId = $this->requestStoreId($request);

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.',
            ], 400);
        }

        $environment = $request->input('environment');
        $currency = strtoupper($request->input('currency', app(\App\Services\StripeCurrencyConnectionResolver::class)->defaultCurrency((int) $storeId) ?? ''));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return response()->json(['status' => false, 'message' => 'A valid store currency is required.'], 422);
        }
        if (!Currency::where('store_id', $storeId)
            ->where('code', $currency)
            ->where('enabled', true)
            ->where('is_transactional', true)
            ->exists()) {
            return response()->json(['status' => false, 'message' => 'The selected currency is not enabled for transactions in this store.'], 422);
        }

        $store = $this->requestStore($request);

        if (!$store) {
            return response()->json([
                'status' => false,
                'message' => 'Active store not found.',
            ], 404);
        }

        $stripeConfig = config(
            "services.stripe.connect.{$environment}"
        );

        $clientId = $stripeConfig['client_id'] ?? null;
        $redirectUri = $stripeConfig['redirect_uri'] ?? null;

        if (!$clientId || !$redirectUri) {
            return response()->json([
                'status' => false,
                'message' => "Stripe {$environment} Connect is not configured.",
            ], 500);
        }

        $state = Str::random(64);

        Cache::put(
            'stripe_connect_state:' . hash('sha256', $state),
            [
                'store_hash' => $store->store_hash,
                'environment' => $environment,
                'currency' => $currency,
                'created_at' => now()->timestamp,
            ],
            now()->addMinutes(10)
        );

        $stripeUser = [];

        if (!empty($store->name)) {
            $stripeUser['business_name'] = $store->name;
        }

        if (!empty($store->base_url)) {
            $stripeUser['url'] = $store->base_url;
        }

        $params = [
            'client_id' => $clientId,
            'response_type' => 'code',
            'scope' => 'read_write',
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ];

        if (!empty($stripeUser)) {
            $params['stripe_user'] = $stripeUser;
        }

        $authorizationUrl = 'https://connect.stripe.com/oauth/authorize?'
            . http_build_query($params);

        return response()->json([
            'status' => true,
            'environment' => $environment,
            'currency' => $currency,
            'authorization_url' => $authorizationUrl,
        ]);
    }

    
    /**
     * Handle Stripe OAuth callback.
     */
    // public function callback(Request $request)
    // {
    //     if ($request->filled('error')) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => $request->input('error_description')
    //                 ?: 'Stripe connection was cancelled.',
    //         ], 400);
    //     }

    //     $request->validate([
    //         'code' => 'required|string',
    //         'state' => 'required|string',
    //     ]);

    //     $stateKey = 'stripe_connect_state:'
    //         . hash('sha256', $request->input('state'));

    //     $stateData = Cache::pull($stateKey);

    //     if (!$stateData || empty($stateData['store_hash'])) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Invalid or expired Stripe connection state.',
    //         ], 400);
    //     }

    //     $secret = config('services.stripe.secret');
    //     $clientId = config('services.stripe.connect.client_id');

    //     if (!$secret || !$clientId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Stripe Connect configuration is incomplete.',
    //         ], 500);
    //     }

    //     try {
    //         // Exchange authorization code for connected account credentials.
    //         $response = Http::asForm()
    //             ->timeout(30)
    //             ->post('https://connect.stripe.com/oauth/token', [
    //                 'client_secret' => $secret,
    //                 'code' => $request->input('code'),
    //                 'grant_type' => 'authorization_code',
    //             ]);

    //         if (!$response->successful()) {
    //             Log::error('Stripe OAuth token exchange failed', [
    //                 'status' => $response->status(),
    //                 'response' => $response->json(),
    //             ]);

    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Unable to complete Stripe authorization.',
    //             ], 422);
    //         }

    //         $oauthData = $response->json();

    //         if (
    //             empty($oauthData['stripe_user_id']) ||
    //             empty($oauthData['access_token'])
    //         ) {
    //             throw new \RuntimeException(
    //                 'Stripe did not return the required account credentials.'
    //             );
    //         }

    //         $store = $this->tenantResolver->connectByStoreHash(
    //             $stateData['store_hash']
    //         );

    //         $tenantStoreId = (int) (
    //             $store->legacy_store_id ?? $store->id
    //         );

    //         $this->paymentSettings->connectStripeAccount(
    //             $tenantStoreId,
    //             $oauthData
    //         );

    //         // Save account reference in the central store registry.
    //         DB::connection('central')
    //             ->table('stores')
    //             ->where('store_hash', $stateData['store_hash'])
    //             ->update([
    //                 'stripe_account_id' => $oauthData['stripe_user_id'],
    //                 'stripe_livemode' => (bool) ($oauthData['livemode'] ?? false),
    //                 'stripe_connected_at' => now(),
    //                 'updated_at' => now(),
    //             ]);

    //         $this->tenantResolver->disconnect();

    //         Log::info('Stripe account connected successfully', [
    //             'store_hash' => $stateData['store_hash'],
    //             'stripe_account_id' => $oauthData['stripe_user_id'],
    //             'livemode' => $oauthData['livemode'] ?? false,
    //         ]);

    //         // Return merchant to the store admin payment settings page.
    //         $frontendUrl = rtrim(config('app.dashboard_url'), '/');

    //         if ($frontendUrl) {
    //             return redirect(
    //                 $frontendUrl . '/admin/payment-settings?stripe=connected'
    //             );
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Stripe connected successfully.',
    //         ]);
    //     } catch (\Throwable $e) {
    //         $this->tenantResolver->disconnect();

    //         Log::error('Stripe Connect callback failed', [
    //             'store_hash' => $stateData['store_hash'] ?? null,
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Stripe connection could not be completed.',
    //         ], 500);
    //     }
    // }

    

    
    /**
     * Handle Stripe OAuth callback.
     */
    public function callback(Request $request)
    {
        $correlationId = $request->header('X-Request-ID');
        if (!is_string($correlationId)
            || !preg_match('/^[A-Za-z0-9._-]{1,80}$/', $correlationId)) {
            $correlationId = (string) Str::uuid();
        }

        $stage = 'callback_received';
        $environment = null;
        Log::info('Stripe Connect callback stage', [
            'correlation_id' => $correlationId,
            'stage' => $stage,
        ]);

        if (!$request->filled('state') || !is_string($request->input('state'))) {
            Log::warning('Stripe Connect callback stage failed', [
                'correlation_id' => $correlationId,
                'stage' => 'required_parameters_invalid',
                'missing' => ['state'],
            ]);

            return $this->callbackOutcome('expired', null, 'Stripe authorization state is missing or invalid.', 400);
        }

        $stateKey = 'stripe_connect_state:'
            . hash('sha256', $request->input('state'));

        // Claim the one-time callback before consuming state or contacting
        // Stripe. This prevents concurrent callback deliveries from both
        // exchanging the same authorization code.
        $callbackClaimKey = 'stripe_connect_callback_claim:'
            . hash('sha256', $request->input('state'));

        if (!Cache::add($callbackClaimKey, true, now()->addMinutes(10))) {
            // Already used (replayed) callback: never processed twice.
            Log::warning('Stripe Connect callback stage failed', [
                'correlation_id' => $correlationId,
                'stage' => 'state_validation_failed',
            ]);

            return $this->callbackOutcome('expired', null, 'Invalid or expired Stripe connection state.', 400);
        }

        $stateData = Cache::pull($stateKey);

        if (
            !$stateData ||
            empty($stateData['store_hash']) ||
            empty($stateData['environment']) ||
            empty($stateData['currency']) ||
            !in_array($stateData['environment'], ['sandbox', 'live'], true) ||
            !is_string($stateData['currency']) ||
            !preg_match('/^[A-Za-z]{3}$/', $stateData['currency'])
        ) {
            // Expired, unknown or malformed state (store/currency context).
            Log::warning('Stripe Connect callback stage failed', [
                'correlation_id' => $correlationId,
                'stage' => 'state_validation_failed',
            ]);

            return $this->callbackOutcome('expired', null, 'Invalid or expired Stripe connection state.', 400);
        }

        $environment = $stateData['environment'];
        $currency = strtoupper($stateData['currency']);
        Log::info('Stripe Connect callback stage', [
            'correlation_id' => $correlationId,
            'stage' => 'state_validated',
            'store_hash' => $stateData['store_hash'],
            'environment' => $environment,
        ]);

        if ($request->filled('error')) {
            Log::warning('Stripe Connect callback stage failed', [
                'correlation_id' => $correlationId,
                'stage' => 'authorization_denied',
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
                'currency' => $currency,
                'stripe_error_code' => $this->safeStripeErrorValue(
                    $request->input('error')
                ),
            ]);

            // The state was consumed above; nothing is exchanged or saved.
            return $this->callbackOutcome(
                $request->input('error') === 'access_denied' ? 'cancelled' : 'error',
                $currency,
                'Stripe authorization was canceled or denied.',
                400
            );
        }

        if (!$request->filled('code') || !is_string($request->input('code'))) {
            Log::warning('Stripe Connect callback stage failed', [
                'correlation_id' => $correlationId,
                'stage' => 'required_parameters_invalid',
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
                'missing' => ['code'],
            ]);

            return $this->callbackOutcome('error', $currency, 'Stripe authorization code is missing or invalid.', 422);
        }

        Log::info('Stripe Connect callback stage', [
            'correlation_id' => $correlationId,
            'stage' => 'callback_parameters_validated',
            'store_hash' => $stateData['store_hash'],
            'environment' => $environment,
        ]);

        $stripeConfig = config("services.stripe.connect.{$environment}");

        $secret = $stripeConfig['secret'] ?? null;
        $clientId = $stripeConfig['client_id'] ?? null;

        Log::info('Stripe Connect runtime configuration diagnostic', [
            'correlation_id' => $correlationId,
            'selected_environment' => $environment,
            'configuration_cached' => app()->configurationIsCached(),
            'environments' => $this->stripeCredentialDiagnostics(),
        ]);

        if (!$secret || !$clientId) {
            Log::error('Stripe Connect callback stage failed', [
                'correlation_id' => $correlationId,
                'stage' => 'platform_configuration_missing',
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
            ]);

            return $this->callbackOutcome('error', $currency, 'Stripe Connect configuration is incomplete.', 500);
        }

        try {
            $stage = 'token_exchange_attempted';
            Log::info('Stripe Connect callback stage', [
                'correlation_id' => $correlationId,
                'stage' => $stage,
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
            ]);

            // Exchange authorization code using the selected environment.
            $response = Http::asForm()
                ->timeout(30)
                ->post('https://connect.stripe.com/oauth/token', [
                    'client_secret' => $secret,
                    'code' => $request->input('code'),
                    'grant_type' => 'authorization_code',
                ]);

            if (!$response->successful()) {
                $stripeError = $response->json('error');
                Log::error('Stripe Connect callback stage failed', [
                    'correlation_id' => $correlationId,
                    'stage' => 'token_exchange_failed',
                    'store_hash' => $stateData['store_hash'],
                    'environment' => $environment,
                    'status' => $response->status(),
                    'stripe_error_type' => is_array($stripeError)
                        ? $this->safeStripeErrorValue($stripeError['type'] ?? null)
                        : null,
                    'stripe_error_code' => is_array($stripeError)
                        ? $this->safeStripeErrorValue($stripeError['code'] ?? null)
                        : $this->safeStripeErrorValue($stripeError),
                ]);

                // invalid_grant: the authorization code was expired, already
                // used or revoked - the merchant has to authorize again.
                $errorCode = is_array($stripeError) ? ($stripeError['code'] ?? null) : $stripeError;

                return $this->callbackOutcome(
                    $errorCode === 'invalid_grant' ? 'reconnect_required' : 'error',
                    $currency,
                    'Stripe could not complete this authorization. Start a fresh connection attempt.',
                    422
                );
            }

            $oauthData = $response->json();

            if (
                !is_array($oauthData) ||
                !is_string($oauthData['stripe_user_id'] ?? null) ||
                !str_starts_with($oauthData['stripe_user_id'], 'acct_') ||
                !is_string($oauthData['access_token'] ?? null) ||
                $oauthData['access_token'] === '' ||
                !is_bool($oauthData['livemode'] ?? null)
            ) {
                Log::error('Stripe Connect callback stage failed', [
                    'correlation_id' => $correlationId,
                    'stage' => 'account_details_invalid',
                    'store_hash' => $stateData['store_hash'],
                    'environment' => $environment,
                ]);

                return $this->callbackOutcome('error', $currency, 'Stripe returned incomplete account details.', 422);
            }

            Log::info('Stripe Connect callback stage', [
                'correlation_id' => $correlationId,
                'stage' => 'token_exchange_succeeded',
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
            ]);

            // Ensure Stripe returned an account for the selected environment.
            $expectedLivemode = $environment === 'live';
            $actualLivemode = (bool) ($oauthData['livemode'] ?? false);

            if ($actualLivemode !== $expectedLivemode) {
                Log::error('Stripe Connect callback stage failed', [
                    'correlation_id' => $correlationId,
                    'stage' => 'account_environment_mismatch',
                    'store_hash' => $stateData['store_hash'],
                    'environment' => $environment,
                    'livemode' => $actualLivemode,
                ]);

                return $this->callbackOutcome('error', $currency, 'The connected Stripe account environment does not match the selected environment.', 422);
            }

            $stage = 'account_details_validated';
            Log::info('Stripe Connect callback stage', [
                'correlation_id' => $correlationId,
                'stage' => $stage,
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
                'livemode' => $actualLivemode,
            ]);

            // Being connected is not enough: confirm the account can charge
            // in this currency before saving it. A transient Stripe read
            // failure leaves the status unverified rather than blocking.
            $stage = 'account_capabilities_attempted';
            $statusService = app(\App\Services\StripeAccountStatusService::class);
            $accountStatus = null;
            try {
                $accountStatus = $statusService->fetch($oauthData['stripe_user_id'], $environment);
            } catch (\Stripe\Exception\PermissionException $permissionException) {
                // The platform cannot read the account it was just given
                // (access revoked or not granted): authorize again.
                Log::warning('Stripe Connect callback stage failed', [
                    'correlation_id' => $correlationId,
                    'stage' => 'account_access_denied',
                    'store_hash' => $stateData['store_hash'],
                    'environment' => $environment,
                ]);

                return $this->callbackOutcome('reconnect_required', $currency, 'Stripe account access was not granted. Connect the account again.', 422);
            } catch (\Throwable $statusException) {
                Log::warning('Stripe Connect callback stage failed', [
                    'correlation_id' => $correlationId,
                    'stage' => 'account_capabilities_unavailable',
                    'store_hash' => $stateData['store_hash'],
                    'environment' => $environment,
                    'exception_type' => get_class($statusException),
                ]);
            }
            if ($accountStatus
                && $statusService->evaluate($accountStatus, $currency)['reason'] === 'currency_not_supported') {
                Log::warning('Stripe Connect callback stage failed', [
                    'correlation_id' => $correlationId,
                    'stage' => 'account_currency_not_supported',
                    'store_hash' => $stateData['store_hash'],
                    'environment' => $environment,
                    'currency' => $currency,
                ]);
                $this->deauthorizeQuietly($oauthData['stripe_user_id'], $environment);

                return $this->callbackOutcome('error', $currency, "This Stripe account cannot accept payments in {$currency}. Connect an account that supports {$currency}.", 422);
            }

            $stage = 'store_resolution_attempted';
            $store = $this->tenantResolver->connectByStoreHash(
                $stateData['store_hash']
            );

            if (!$store || ($store->store_hash ?? null) !== $stateData['store_hash']) {
                throw new RuntimeException('Resolved Stripe store context did not match the OAuth state.');
            }

            Log::info('Stripe Connect callback stage', [
                'correlation_id' => $correlationId,
                'stage' => 'store_resolved',
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
                'store_id' => $store->legacy_store_id ?? null,
            ]);

            $tenantStoreId = app(\App\Services\StoreIdentity::class)->storeId($store);
            if ($tenantStoreId === null) {
                throw new RuntimeException('The store has no store ID (legacy_store_id).');
            }

            $stage = 'tenant_connection_persistence_attempted';
            app(\App\Services\StripeCurrencyConnectionService::class)->connect(
                $tenantStoreId,
                $currency,
                $oauthData,
                $accountStatus
            );
            $stage = 'tenant_connection_persisted';

            $this->tenantResolver->disconnect();

            Log::info('Stripe Connect callback stage', [
                'correlation_id' => $correlationId,
                'stage' => 'connection_persisted',
                'store_hash' => $stateData['store_hash'],
                'environment' => $environment,
                'livemode' => $actualLivemode,
            ]);

            // Return the merchant to the dashboard Stripe settings page.
            return $this->callbackOutcome('success', $currency, 'Stripe connected successfully.', 200, [
                'environment' => $environment,
            ]);
        } catch (\Throwable $e) {
            $this->tenantResolver->disconnect();

            Log::error('Stripe Connect callback stage failed', [
                'correlation_id' => $correlationId,
                'stage' => $stage,
                'store_hash' => $stateData['store_hash'] ?? null,
                'environment' => $environment,
                'exception_type' => get_class($e),
            ]);

            return $this->callbackOutcome('error', $currency ?? null, 'Stripe connection could not be completed. Start a fresh connection attempt.', 500);
        }
    }

    /**
     * Where the browser-based OAuth callback sends the merchant, for every
     * outcome: the dashboard Stripe settings page on app.dashboard_url
     * (DASHBOARD_URL) + services.stripe.connect.dashboard_return_path, with
     * only ?stripe_status=success|cancelled|expired|error|reconnect_required
     * and the currency from the validated OAuth state. The target comes from
     * configuration only (never from the request), so it is not an open
     * redirect, and no code, state, token or Stripe error is ever included.
     *
     * Without a configured dashboard URL (API clients, local development)
     * the previous JSON response is returned, with the same stripeStatus.
     */
    private function callbackOutcome(string $status, ?string $currency, string $message, int $httpStatus, array $extra = [])
    {
        $currency = is_string($currency) && preg_match('/^[A-Za-z]{3}$/', $currency) ? strtoupper($currency) : null;
        $dashboard = rtrim((string) config('app.dashboard_url'), '/');

        if ($dashboard !== '' && preg_match('~^https?://[^/?#\s]+~i', $dashboard)) {
            $path = '/' . ltrim((string) config('services.stripe.connect.dashboard_return_path', '/manage/settings/payment/stripeocs'), '/');

            return redirect()->away(
                $dashboard . $path . '?' . http_build_query(array_filter(
                    ['stripe_status' => $status, 'currency' => $currency],
                    fn ($value) => $value !== null
                ))
            );
        }

        return response()->json(array_merge([
            'status' => $status === 'success',
            'message' => $message,
            'stripeStatus' => $status,
            'currency' => $currency,
        ], $extra), $httpStatus);
    }

    /**
     * GET /stripe/connect/currencies
     *
     * One view of every enabled store currency and the Stripe account (if
     * any) that will take payments in it. Credentials are never included.
     */
    public function currencies(Request $request)
    {
        $storeId = $this->requestStoreId($request);
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected.'], 400);
        }

        $store = $this->requestStore($request);
        if (!$store) {
            return response()->json(['status' => false, 'message' => 'Store not found.'], 404);
        }

        try {
            $this->tenantResolver->connectByStoreHash($store->store_hash);
            $tenantStoreId = (int) $storeId;
            $resolver = app(\App\Services\StripeCurrencyConnectionResolver::class);
            $statusService = app(\App\Services\StripeAccountStatusService::class);

            $currencies = Currency::where('store_id', $tenantStoreId)
                ->where('enabled', true)
                ->orderByDesc('is_default')
                ->orderBy('code')
                ->get()
                ->map(function (Currency $currency) use ($tenantStoreId, $resolver, $statusService) {
                    $code = strtoupper((string) $currency->code);
                    $connection = null;
                    $connectionError = null;
                    try {
                        $connection = $resolver->resolve($tenantStoreId, $code);
                    } catch (RuntimeException $e) {
                        $connectionError = 'connection_inconsistent';
                    }

                    $status = $connection['accountStatus'] ?? null;
                    $evaluation = $connection
                        ? $statusService->evaluate($status, $code)
                        : ['available' => false, 'reason' => $connectionError ?? 'not_connected', 'verified' => false];
                    $connected = (bool) ($connection['isConnected'] ?? false);

                    return [
                        'currency' => $code,
                        'name' => $currency->name,
                        'isDefault' => (bool) $currency->is_default,
                        'isTransactional' => (bool) $currency->is_transactional,
                        'stripe' => [
                            'connected' => $connected,
                            'accountId' => $connection['stripeAccountId'] ?? null,
                            'environment' => $connection['environment'] ?? null,
                            'livemode' => $connection['livemode'] ?? null,
                            'connectionType' => $connection['connectionType'] ?? null,
                            // Stripe.js context for creating cards on this
                            // currency's account (e.g. dashboard manual orders).
                            // Platform key of the connection's environment;
                            // null when it is missing or of the other mode.
                            'publishableKey' => $connected
                                ? \App\Services\StripePlatformKeys::connect((string) ($connection['environment'] ?? ''))['key']
                                : null,
                            'isEnabled' => (bool) ($connection['isEnabled'] ?? false),
                            'isConfigured' => (bool) ($connection['isConfigured'] ?? false),
                            'isLegacyConnection' => (bool) ($connection['legacy'] ?? false),
                            'canConnect' => (bool) $currency->is_transactional,
                            'available' => $connected
                                && !empty($connection['isEnabled'])
                                && $evaluation['available'],
                            'unavailableReason' => $connected && empty($connection['isEnabled'])
                                ? 'disabled'
                                : $evaluation['reason'],
                            'accountStatus' => [
                                'verified' => $evaluation['verified'],
                                'chargesEnabled' => $status['chargesEnabled'] ?? null,
                                'cardPayments' => $status['cardPayments'] ?? null,
                                'country' => $status['country'] ?? null,
                                'defaultCurrency' => $status['defaultCurrency'] ?? null,
                                'currencySupported' => isset($status['supportedCurrencies']) && is_array($status['supportedCurrencies'])
                                    ? in_array($code, $status['supportedCurrencies'], true)
                                    : null,
                                'verifiedAt' => $status['verifiedAt'] ?? null,
                            ],
                        ],
                    ];
                })
                ->values()
                ->all();

            $connectEnabled = \App\Services\StripeConnectAccountResolver::connectEnabled();

            return response()->json([
                'status' => true,
                'data' => [
                    // Which account new payments use right now. In platform
                    // mode connections can be prepared but are not charged.
                    'paymentAccountMode' => $connectEnabled ? 'connect' : 'platform',
                    // Platform mode: every currency is charged on this key's
                    // account, with no connected-account context.
                    'platformPublishableKey' => $connectEnabled ? null : \App\Services\StripePlatformKeys::legacy()['key'],
                    'connectEnabled' => $connectEnabled,
                    'dynamicSettingsEnabled' => filter_var(
                        config('services.stripe.connect.dynamic_settings_enabled', false),
                        FILTER_VALIDATE_BOOLEAN
                    ),
                    'currencies' => $currencies,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Stripe currency connection overview failed', [
                'store_hash' => $store->store_hash,
                'exception_type' => get_class($e),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve Stripe currency connections.',
            ], 500);
        } finally {
            $this->tenantResolver->disconnect();
        }
    }

    /**
     * POST /stripe/connect/refresh-status { currency }
     *
     * Re-read the connected account's capabilities from Stripe, e.g. for
     * connections made before capability tracking or after onboarding.
     */
    public function refreshStatus(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'currency' => ['required', 'string', 'size:3', 'alpha'],
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'A valid currency is required.', 'errors' => $validator->errors()], 422);
        }

        $storeId = $this->requestStoreId($request);
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected.'], 400);
        }
        $currency = strtoupper($request->input('currency'));

        try {
            $connection = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolve((int) $storeId, $currency);
            if (!$connection || empty($connection['isConnected']) || !empty($connection['legacy'])) {
                return response()->json([
                    'status' => false,
                    'message' => !empty($connection['legacy'])
                        ? 'This currency still uses the legacy store-wide Stripe connection. Run stripe:backfill-currency-connections first.'
                        : 'No currency-specific Stripe connection exists for this currency.',
                ], 422);
            }

            $status = app(\App\Services\StripeAccountStatusService::class)
                ->fetch($connection['stripeAccountId'], $connection['environment'], [
                    'storeId' => (int) $storeId, 'currency' => $currency,
                ]);
            \App\Models\StoreStripeCurrencyConnection::forStore((int) $storeId)
                ->forCurrency($currency)
                ->where('stripe_account_id', $connection['stripeAccountId'])
                ->first()
                ?->update(['account_status' => $status]);
            // Activates a currency that was waiting for the account to become
            // chargeable (never one the user disabled).
            $activation = app(\App\Services\StripeCurrencyConnectionService::class)
                ->syncActivation((int) $storeId, $currency, $status, false);

            $evaluation = app(\App\Services\StripeAccountStatusService::class)->evaluate($status, $currency);

            return response()->json([
                'status' => true,
                'data' => [
                    'currency' => $currency,
                    'available' => $evaluation['available'],
                    'unavailableReason' => $evaluation['reason'],
                    'chargesEnabled' => $status['chargesEnabled'],
                    'cardPayments' => $status['cardPayments'],
                    'detailsSubmitted' => $status['detailsSubmitted'],
                    'activation' => $activation,
                    'accountType' => $status['type'],
                    'requirements' => $status['requirements'],
                    'country' => $status['country'],
                    'currencySupported' => is_array($status['supportedCurrencies'])
                        ? in_array($currency, $status['supportedCurrencies'], true)
                        : null,
                    'verifiedAt' => $status['verifiedAt'],
                    // Apple Pay / Google Pay: storefront domain registration
                    // and wallet status on this account (no credentials).
                    'walletEligibility' => $this->walletEligibilityData((int) $storeId, $currency, $status),
                ],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Stripe account status refresh failed', [
                'store_id' => $storeId,
                'currency' => $currency,
                'exception_type' => get_class($e),
            ]);

            return response()->json(['status' => false, 'message' => 'Unable to refresh the Stripe account status.'], 502);
        }
    }

    /**
     * POST /stripe/connect/wallet-domain { currency }
     *
     * Register the storefront domain (stores.base_url) for Apple Pay and
     * Google Pay on the Stripe account connected for this currency (direct
     * charges need it on the connected account), then record the result.
     * Only this explicit merchant action writes to the Stripe account.
     */
    public function registerWalletDomain(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'currency' => ['required', 'string', 'size:3', 'alpha'],
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'A valid currency is required.', 'errors' => $validator->errors()], 422);
        }

        $storeId = $this->requestStoreId($request);
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected.'], 400);
        }
        $currency = strtoupper($request->input('currency'));

        $domain = \App\Services\StripeWalletEligibilityService::storefrontDomain((int) $storeId);
        if ($domain === null) {
            return response()->json([
                'status' => false,
                'message' => 'Set the storefront URL for this store before registering it for Apple Pay and Google Pay.',
                'unavailableReason' => 'storefront_domain_missing',
            ], 422);
        }

        try {
            $connection = app(\App\Services\StripeCurrencyConnectionResolver::class)->resolve((int) $storeId, $currency);
            if (!$connection || empty($connection['isConnected']) || !empty($connection['legacy'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'No currency-specific Stripe connection exists for this currency.',
                ], 422);
            }
            $secret = config("services.stripe.connect.{$connection['environment']}.secret");
            if (!is_string($secret) || $secret === '') {
                return response()->json(['status' => false, 'message' => 'Stripe is not configured for this environment.'], 422);
            }

            $wallets = app(\App\Services\StripeWalletEligibilityService::class)->registerDomain(
                new \Stripe\StripeClient($secret),
                (string) $connection['stripeAccountId'],
                $domain,
                \App\Services\StripeWalletEligibilityService::paymentMethodConfigurationFor((int) $storeId, $currency)
            );

            $record = \App\Models\StoreStripeCurrencyConnection::forStore((int) $storeId)
                ->forCurrency($currency)
                ->where('stripe_account_id', $connection['stripeAccountId'])
                ->first();
            $status = is_array($record?->account_status) ? $record->account_status : [];
            $status['wallets'] = $wallets;
            $record?->update(['account_status' => $status]);

            Log::info('Stripe wallet domain registered', [
                'store_id' => $storeId,
                'currency' => $currency,
                'stripe_account_id' => $connection['stripeAccountId'],
                'domain' => $domain,
                'apple_pay_status' => $wallets['applePay']['status'] ?? null,
                'google_pay_status' => $wallets['googlePay']['status'] ?? null,
            ]);

            return response()->json([
                'status' => true,
                'data' => [
                    'currency' => $currency,
                    'walletEligibility' => $this->walletEligibilityData((int) $storeId, $currency, $status),
                ],
            ]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            Log::warning('Stripe wallet domain registration failed', [
                'store_id' => $storeId,
                'currency' => $currency,
                'domain' => $domain,
                'stripe_error_code' => $e->getStripeCode(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Stripe could not register the storefront domain: ' . $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Stripe wallet domain registration failed', [
                'store_id' => $storeId,
                'currency' => $currency,
                'exception_type' => get_class($e),
            ]);

            return response()->json(['status' => false, 'message' => 'Unable to register the storefront domain with Stripe.'], 502);
        }
    }

    /**
     * Wallet eligibility for the dashboard: the recorded domain check and
     * whether the account can serve each wallet (whatever the switch says).
     */
    private function walletEligibilityData(int $storeId, string $currency, array $status): array
    {
        $domain = \App\Services\StripeWalletEligibilityService::storefrontDomain($storeId);
        $pmc = \App\Services\StripeWalletEligibilityService::paymentMethodConfigurationFor($storeId, $currency);
        $wallets = $status['wallets'] ?? null;
        $result = [
            'domain' => $domain,
            'domainRegistered' => is_array($wallets) && !empty($wallets['domainId']) && ($wallets['domain'] ?? null) === $domain,
            'domainEnabled' => (bool) ($wallets['domainEnabled'] ?? false),
            'verifiedAt' => $wallets['verifiedAt'] ?? null,
        ];
        foreach (['applePay', 'googlePay'] as $wallet) {
            $check = \App\Services\StripeWalletEligibilityService::availability($wallet, true, false, $status, $domain, $pmc);
            $result[$wallet] = [
                'eligible' => $check['available'],
                'unavailableReason' => $check['reason'],
                'domainStatus' => $wallets[$wallet]['status'] ?? null,
                'stripeMessage' => $wallets[$wallet]['error'] ?? null,
            ];
        }

        return $result;
    }

    /**
     * Release an OAuth grant we decided not to keep. Best effort: the
     * account is never persisted either way.
     */
    private function deauthorizeQuietly(string $accountId, string $environment): void
    {
        $stripeConfig = config("services.stripe.connect.{$environment}", []);
        if (empty($stripeConfig['secret']) || empty($stripeConfig['client_id'])) {
            return;
        }

        try {
            Http::withBasicAuth($stripeConfig['secret'], '')
                ->asForm()
                ->timeout(30)
                ->post('https://connect.stripe.com/oauth/deauthorize', [
                    'client_id' => $stripeConfig['client_id'],
                    'stripe_user_id' => $accountId,
                ]);
        } catch (\Throwable) {
            // The grant is unused; Stripe shows it until the merchant removes it.
        }
    }

    private function safeStripeErrorValue(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $value)) {
            return null;
        }

        return $value;
    }

    /**
     * Describe the effective Stripe Connect configuration without logging
     * credential values. Short hashes let operators compare deployments.
     */
    private function stripeCredentialDiagnostics(): array
    {
        $diagnostics = [];

        foreach (['sandbox', 'live'] as $environment) {
            $configuration = config("services.stripe.connect.{$environment}", []);
            $clientId = $configuration['client_id'] ?? null;
            $secret = $configuration['secret'] ?? null;
            $redirectUri = $configuration['redirect_uri'] ?? null;

            $secretMode = match (true) {
                is_string($secret) && preg_match('/^(sk|rk)_test_/', $secret) === 1 => 'test',
                is_string($secret) && preg_match('/^(sk|rk)_live_/', $secret) === 1 => 'live',
                is_string($secret) && $secret !== '' => 'unknown',
                default => 'missing',
            };

            $diagnostics[$environment] = [
                'client_id_present' => is_string($clientId) && $clientId !== '',
                'client_id_fingerprint' => is_string($clientId) && $clientId !== ''
                    ? substr(hash('sha256', $clientId), 0, 10)
                    : null,
                'platform_secret_present' => is_string($secret) && $secret !== '',
                'platform_secret_mode' => $secretMode,
                'platform_secret_fingerprint' => is_string($secret) && $secret !== ''
                    ? substr(hash('sha256', $secret), 0, 10)
                    : null,
                'redirect_uri_present' => is_string($redirectUri) && $redirectUri !== '',
                'redirect_uri_fingerprint' => is_string($redirectUri) && $redirectUri !== ''
                    ? substr(hash('sha256', $redirectUri), 0, 10)
                    : null,
            ];
        }

        return $diagnostics;
    }


    
    /**
     * Get safe connection status for the current store.
     */
    // public function status()
    // {
    //     $storeId = current_store_id();

    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected.',
    //         ], 400);
    //     }

    //     $store = DB::connection('central')
    //         ->table('stores')
    //         ->where('legacy_store_id', $storeId)
    //         ->where('provisioning_status', 'active')
    //         ->first();

    //     if (!$store) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not found.',
    //         ], 404);
    //     }

    //     try {
    //         $this->tenantResolver->connectByStoreHash($store->store_hash);

    //         $connection = $this->paymentSettings
    //             ->getStripeConnectionStatus((int) (
    //                 $store->legacy_store_id ?? $store->id
    //             ));

    //         return response()->json([
    //             'status' => true,
    //             'data' => $connection,
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Stripe connection status lookup failed', [
    //             'store_hash' => $store->store_hash,
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to retrieve Stripe connection status.',
    //         ], 500);
    //     } finally {
    //         $this->tenantResolver->disconnect();
    //     }
    // }


    /**
     * Get Stripe connection status for the current store.
     */
    public function status(Request $request)
    {
        $currencyValidation = \Illuminate\Support\Facades\Validator::make($request->query(), [
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
        ]);
        if ($currencyValidation->fails()) {
            return response()->json(['status' => false, 'message' => 'Invalid currency.'], 422);
        }
        $storeId = $this->requestStoreId($request);

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.',
            ], 400);
        }

        $store = $this->requestStore($request);

        if (!$store) {
            return response()->json([
                'status' => false,
                'message' => 'Store not found.',
            ], 404);
        }

        try {
            $this->tenantResolver->connectByStoreHash($store->store_hash);

            $tenantStoreId = (int) $storeId;
            $currency = $request->query('currency');
            $connection = $currency
                ? $this->paymentSettings->getStripeCurrencyConnectionStatus($tenantStoreId, strtoupper($currency))
                : $this->paymentSettings->getStripeConnectionStatus($tenantStoreId);

            // Determine the environment from the central store registry.
            if (!$currency) {
                $environment = $store->stripe_account_id
                    ? ((bool) $store->stripe_livemode ? 'live' : 'sandbox')
                    : null;
                $connection['environment'] = $environment;
                if ($connection['connected']) {
                    $connection['account_id'] = $store->stripe_account_id ?: $connection['account_id'];
                    $connection['livemode'] = (bool) $store->stripe_livemode;
                }
            }

            return response()->json([
                'status' => true,
                'data' => $connection,
            ]);

        } catch (\Throwable $e) {
            Log::error('Stripe connection status lookup failed', [
                'store_hash' => $store->store_hash,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to retrieve Stripe connection status.',
            ], 500);

        } finally {
            $this->tenantResolver->disconnect();
        }
    }


    /**
     * Disconnect the current store's Stripe account.
     */
    // public function disconnect()
    // {
    //     $storeId = current_store_id();

    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected.',
    //         ], 400);
    //     }

    //     $store = DB::connection('central')
    //         ->table('stores')
    //         ->where('legacy_store_id', $storeId)
    //         ->where('provisioning_status', 'active')
    //         ->first();

    //     if (!$store || !$store->stripe_account_id) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'No Stripe account is connected.',
    //         ], 404);
    //     }

    //     $connectedAccountId = $store->stripe_account_id;

    //     try {
    //         $this->tenantResolver->connectByStoreHash($store->store_hash);

    //         $credentials = $this->paymentSettings->getCredentials(
    //             (int) ($store->legacy_store_id ?? $store->id),
    //             'stripe'
    //         );

    //         if (!$credentials || empty($credentials['stripe_user_id'])) {
    //             throw new \RuntimeException(
    //                 'Stored Stripe connection credentials are missing.'
    //             );
    //         }

    //         // Revoke OAuth authorization with Stripe.
    //         $response = Http::withBasicAuth(
    //             config('services.stripe.secret'),
    //             ''
    //         )
    //             ->asForm()
    //             ->timeout(30)
    //             ->post('https://connect.stripe.com/oauth/deauthorize', [
    //                 'client_id' => config('services.stripe.connect.client_id'),
    //                 'stripe_user_id' => $connectedAccountId,
    //             ]);

    //         if (!$response->successful()) {
    //             Log::error('Stripe deauthorization failed', [
    //                 'store_hash' => $store->store_hash,
    //                 'response' => $response->json(),
    //             ]);

    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Stripe could not revoke the connection.',
    //             ], 422);
    //         }

    //         $this->paymentSettings->disconnectStripeAccount(
    //             (int) ($store->legacy_store_id ?? $store->id)
    //         );

    //         DB::connection('central')
    //             ->table('stores')
    //             ->where('id', $store->id)
    //             ->update([
    //                 'stripe_account_id' => null,
    //                 'stripe_livemode' => null,
    //                 'stripe_connected_at' => null,
    //                 'updated_at' => now(),
    //             ]);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Stripe disconnected successfully.',
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Stripe disconnect failed', [
    //             'store_hash' => $store->store_hash,
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to disconnect Stripe.',
    //         ], 500);
    //     } finally {
    //         $this->tenantResolver->disconnect();
    //     }
    // }


    
    /**
     * Disconnect the current store's Stripe account.
     */
    // public function disconnect()
    // {
    //     $storeId = current_store_id();

    //     if (!$storeId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Store not selected.',
    //         ], 400);
    //     }

    //     $store = DB::connection('central')
    //         ->table('stores')
    //         ->where('legacy_store_id', $storeId)
    //         ->where('provisioning_status', 'active')
    //         ->first();

    //     if (!$store || !$store->stripe_account_id) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'No Stripe account is connected.',
    //         ], 404);
    //     }

    //     // Select the same environment used when the account was connected.
    //     $environment = (bool) $store->stripe_livemode
    //         ? 'live'
    //         : 'sandbox';

    //     $stripeConfig = config("services.stripe.connect.{$environment}");

    //     $secret = $stripeConfig['secret'] ?? null;
    //     $clientId = $stripeConfig['client_id'] ?? null;

    //     if (!$secret || !$clientId) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => "Stripe {$environment} configuration is incomplete.",
    //         ], 500);
    //     }

    //     $connectedAccountId = $store->stripe_account_id;

    //     try {
    //         $this->tenantResolver->connectByStoreHash($store->store_hash);

    //         $credentials = $this->paymentSettings->getCredentials(
    //             (int) ($store->legacy_store_id ?? $store->id),
    //             'stripe'
    //         );

    //         if (
    //             !$credentials ||
    //             empty($credentials['stripe_user_id'])
    //         ) {
    //             throw new \RuntimeException(
    //                 'Stored Stripe connection credentials are missing.'
    //             );
    //         }

    //         // Verify stored account environment before deauthorization.
    //         $storedLivemode = (bool) ($credentials['livemode'] ?? false);
    //         $expectedLivemode = $environment === 'live';

    //         if ($storedLivemode !== $expectedLivemode) {
    //             throw new \RuntimeException(
    //                 'Stored Stripe account environment does not match the central store record.'
    //             );
    //         }

    //         // Revoke OAuth authorization using the matching environment credentials.
    //         $response = Http::withBasicAuth($secret, '')
    //             ->asForm()
    //             ->timeout(30)
    //             ->post('https://connect.stripe.com/oauth/deauthorize', [
    //                 'client_id' => $clientId,
    //                 'stripe_user_id' => $connectedAccountId,
    //             ]);

    //         if (!$response->successful()) {
    //             Log::error('Stripe deauthorization failed', [
    //                 'store_hash' => $store->store_hash,
    //                 'environment' => $environment,
    //                 'response' => $response->json(),
    //             ]);

    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Stripe could not revoke the connection.',
    //             ], 422);
    //         }

    //         $this->paymentSettings->disconnectStripeAccount(
    //             (int) ($store->legacy_store_id ?? $store->id)
    //         );

    //         DB::connection('central')
    //             ->table('stores')
    //             ->where('id', $store->id)
    //             ->update([
    //                 'stripe_account_id' => null,
    //                 'stripe_livemode' => null,
    //                 'stripe_connected_at' => null,
    //                 'updated_at' => now(),
    //             ]);

    //         Log::info('Stripe account disconnected successfully', [
    //             'store_hash' => $store->store_hash,
    //             'environment' => $environment,
    //             'stripe_account_id' => $connectedAccountId,
    //         ]);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Stripe disconnected successfully.',
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Stripe disconnect failed', [
    //             'store_hash' => $store->store_hash,
    //             'environment' => $environment,
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to disconnect Stripe.',
    //         ], 500);
    //     } finally {
    //         $this->tenantResolver->disconnect();
    //     }
    // }


    public function disconnect(Request $request)
    {
        $storeId = $this->requestStoreId($request);

        if (!$storeId) {
            return response()->json([
                'status' => false,
                'message' => 'Store not selected.',
            ], 400);
        }

        try {
            $currency = $request->input('currency') ?? $request->query('currency');
            if ($currency !== null) {
                if (!is_string($currency) || !preg_match('/^[A-Za-z]{3}$/', $currency)) {
                    return response()->json(['status' => false, 'message' => 'A valid currency is required.'], 422);
                }
                app(\App\Services\StripeCurrencyConnectionService::class)
                    ->disconnect((int) $storeId, strtoupper($currency));
                return response()->json(['status' => true, 'message' => 'Stripe disconnected for this currency.']);
            }
            $this->stripeDisconnector->disconnectForStoreId(
                (int) $storeId
            );

            return response()->json([
                'status' => true,
                'message' => 'Stripe disconnected successfully.',
            ]);

        } catch (RuntimeException $e) {
            Log::error('Stripe disconnect failed', [
                'store_id' => $storeId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);

        } catch (\Throwable $e) {
            Log::error('Stripe disconnect failed', [
                'store_id' => $storeId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to disconnect Stripe.',
            ], 500);
        }
    }
}
