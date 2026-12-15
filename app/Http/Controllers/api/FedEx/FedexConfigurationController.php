<?php

namespace App\Http\Controllers\API\FedEx;

use App\Http\Controllers\Controller;
use App\Models\ShippingMethod;
use App\Models\FedexConfiguration;
use App\Models\StoreShippingAddress;
use App\Services\FedEx\FedExRateService;
use App\Services\FedEx\FedExAuthService;
use App\Services\FedEx\FedexAccountService;
use App\Models\FedexAccount;
use App\Support\ApiCase;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * FedEx configuration of a shipping method. The API uses camelCase keys
 * (clientId, accountNumber, enabledServices, ...); legacy snake_case request
 * keys are still accepted. Columns stay snake_case. FedEx codes used as keys
 * (e.g. FEDEX_GROUND) are returned unchanged.
 */
class FedexConfigurationController extends Controller
{
    /** camelCase API field => fedex_configurations column. */
    private const FIELDS = [
        'clientId'            => 'client_id',
        'clientSecret'        => 'client_secret',
        'accountNumber'       => 'account_number',
        'apiBaseUrl'          => 'api_base_url',
        'wsKey'               => 'ws_key',
        'wsPassword'          => 'ws_password',
        'meterNumber'         => 'meter_number',
        'displayName'         => 'display_name',
        'dropoffType'         => 'dropoff_type',
        'packagingType'       => 'packaging_type',
        'packingMethod'       => 'packing_method',
        'rateType'            => 'rate_type',
        'includePackageValue' => 'include_package_value',
        'destinationType'     => 'destination_type',
        'enabledServices'     => 'enabled_services',
    ];

    protected FedExRateService $rateService;
    protected FedExAuthService $authService;

    public function __construct(FedExRateService $rateService, FedExAuthService $authService)
    {
        $this->rateService = $rateService;
        $this->authService = $authService;
    }

    /**
     * Store-scoped shipping method resolve karta hai.
     * store_id na mile to null (400 caller handle karega),
     * method na mile to bhi null (404 caller handle karega).
     */
    protected function resolveMethod(int $methodId): array
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return [null, response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400)];
        }

        $method = ShippingMethod::where('id', $methodId)->where('store_id', $storeId)->first();
        if (!$method) {
            return [null, response()->json([
                'success' => false,
                'message' => 'Shipping method not found.'
            ], 404)];
        }

        return [$method, null];
    }

    /**
     * resolveMethod() for the zone configuration endpoints: the ID must be
     * the zone's FedEx method (methodType fedex_realtime), not the zone ID or
     * another method. 422 otherwise.
     */
    private function resolveFedexMethod(int $methodId): array
    {
        [$method, $error] = $this->resolveMethod($methodId);
        if (!$error && !$method->isFedexRealtime()) {
            $message = 'This shipping method is not a FedEx method. Use the ID of the zone\'s FedEx shipping method (methodType fedex_realtime).';

            return [null, response()->json([
                'success' => false,
                'message' => $message,
                'errors' => ['methodId' => [$message]],
            ], 422)];
        }

        return [$method, $error];
    }

    /**
     * The zone's own FedEx settings. A FedEx method without a saved
     * configuration returns the defaults in the same shape (id and timestamps
     * null); nothing is created until save-config, and nothing is enabled.
     */
    public function show(int $methodId): JsonResponse
    {
        [$method, $error] = $this->resolveFedexMethod($methodId);
        if ($error) return $error;

        $config = $method->fedexConfiguration;
        $unsaved = [];
        if (!$config) {
            $connected = $this->accountConnected($method);
            $config = FedexConfiguration::defaultsFor($method, $connected);
            $unsaved = [
                'message' => 'No FedEx configuration found.',
                // The store's one FedEx account is connected: saving this
                // method needs no credentials.
                'connectedAccountAvailable' => $connected,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $this->configurationData($config, $method),
            'allServices' => FedexConfiguration::allServiceCodes(),
            'pickupTypes' => FedexConfiguration::validPickupTypes(),
            'enabledServices' => $config->getEnabledServiceLabels(),
        ] + $unsaved);
    }

    /**
     * Connection state of the store's FedEx account. Zone rows may keep an
     * old is_connected value, so they are read only for a tenant that has no
     * fedex_accounts table yet.
     */
    private function accountConnected(ShippingMethod $method): bool
    {
        return $this->accounts()->available()
            ? (bool) $this->accounts()->forStore((int) $method->store_id)?->is_connected
            : $this->connectedAccount($method) !== null;
    }

    public function storeOrUpdate(Request $request, int $methodId): JsonResponse
    {
        [$method, $error] = $this->resolveFedexMethod($methodId);
        if ($error) return $error;

        $validated = validator($this->credentialInput($request), [
            'clientId' => 'sometimes|required|string|max:255',
            'clientSecret' => 'sometimes|required|string|max:255',
            'accountNumber' => 'sometimes|required|string|max:50',
            'apiBaseUrl' => 'sometimes|string|url|max:255',
            'wsKey' => 'sometimes|nullable|string|max:255',
            'wsPassword' => 'sometimes|nullable|string|max:255',
            'meterNumber' => 'sometimes|nullable|string|max:50',
            'displayName' => 'sometimes|string|max:255',
            'dropoffType' => 'sometimes|string|max:255',
            'packagingType' => 'sometimes|string',
            'packingMethod' => 'sometimes|string|in:ALL_IN_ONE,INDIVIDUAL',
            'rateType' => 'sometimes|string|in:LIST,ACCOUNT,PREFERRED',
            'includePackageValue' => 'sometimes|boolean',
            'destinationType' => 'sometimes|string|in:COMMERCIAL,RESIDENTIAL',
            // null: a zone saved without services reads back as null.
            'enabledServices' => 'sometimes|nullable|array',
            'enabledServices.*' => 'string',
            'handlingFeeAmount' => 'sometimes|nullable|numeric|min:0',
            'handlingFeeAmountType' => 'sometimes|nullable|string|in:fixed,percentage',
        ])->validate();

        $configFields = ApiCase::toColumns($validated, self::FIELDS);
        $methodFeeFields = ApiCase::toColumns($validated, [
            'handlingFeeAmount' => 'handling_fee_amount',
            'handlingFeeAmountType' => 'handling_fee_amount_type',
        ]);

        // One FedEx account per store: credentials sent with any zone's
        // configuration are the store's global account; the zone saves only
        // its own settings. New or changed credentials are verified with
        // FedEx first: only verified credentials are saved and connect the
        // account. When FedEx rejects them (or cannot be reached) nothing is
        // saved and a 422 is returned.
        $credentialFields = array_intersect_key($configFields, array_flip(self::ACCOUNT_COLUMNS));
        $accounts = $this->accounts();
        $storeId = (int) $method->store_id;
        $useGlobalAccount = $accounts->available();

        if ($useGlobalAccount) {
            // The API URL alone (the default a form loaded from get-config
            // sends back) is no attempt to connect an account that has no
            // credentials: only the zone's settings are saved.
            $onlyApiUrl = array_keys($credentialFields) === ['api_base_url']
                && !$accounts->forStore($storeId)?->hasCredentials();

            if ($credentialFields !== [] && !$onlyApiUrl) {
                $connection = $accounts->connect($storeId, $credentialFields);
                if (!$connection['success']) {
                    return response()->json([
                        'success' => false,
                        'message' => $connection['message'],
                        'errors' => ['credentials' => [$connection['message']]],
                    ], 422);
                }
            }
            $configFields = array_diff_key($configFields, $credentialFields);
        }

        // Tenants not migrated yet (no fedex_accounts table): a zone's first FedEx configuration saved without
        // credentials uses the FedEx account already connected for this
        // store, as before.
        if (!$useGlobalAccount && !$method->fedexConfiguration && !$credentialFields) {
            $account = $this->connectedAccount($method);
            if ($account) {
                foreach (self::ACCOUNT_COLUMNS as $column) {
                    if ($account->{$column} !== null) {
                        $configFields[$column] = $account->{$column};
                    }
                }
                $configFields['is_connected'] = true;
            }
        }

        [$config, $method] = DB::connection($method->getConnectionName())->transaction(function () use ($method, $configFields, $methodFeeFields) {
            $config = FedexConfiguration::updateOrCreate(
                ['shipping_method_id' => $method->id],
                $configFields
            );

            if ($methodFeeFields !== []) {
                $method->update($methodFeeFields);
            }

            return [$config->fresh(), $method->fresh()];
        });

        return response()->json([
            'success' => true,
            'message' => 'FedEx configuration saved successfully.',
            'data' => $this->configurationData($config, $method),
        ]);
    }

    /**
     * Request input in camelCase; empty credential values (a form sending
     * back the never-returned clientSecret as null or "") mean "unchanged".
     */
    private function credentialInput(Request $request): array
    {
        $input = ApiCase::camelInput($request->all());
        foreach (['clientId', 'clientSecret', 'accountNumber', 'apiBaseUrl', 'wsKey', 'wsPassword', 'meterNumber'] as $key) {
            if (array_key_exists($key, $input) && ($input[$key] === null || (is_string($input[$key]) && trim($input[$key]) === ''))) {
                unset($input[$key]);
            }
        }

        return $input;
    }

    /** Account columns shared by every zone's FedEx configuration. */
    private const ACCOUNT_COLUMNS = ['client_id', 'client_secret', 'account_number', 'api_base_url', 'ws_key', 'ws_password', 'meter_number'];

    /** This store's most recently saved connected FedEx configuration, if any. */
    private function connectedAccount(ShippingMethod $method): ?FedexConfiguration
    {
        return FedexConfiguration::query()
            ->where('is_connected', true)
            ->where('shipping_method_id', '!=', $method->id)
            ->whereHas('shippingMethod', fn ($query) => $query->where('store_id', $method->store_id))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }

    /** Existing FedEx config response with additive fee values from its method. */
    private function configurationData(FedexConfiguration $config, ShippingMethod $method): array
    {
        return array_merge(ApiCase::toCamel($config), [
            // Never returned (the key is kept for compatibility).
            'clientSecret' => null,
            'handlingFeeAmount' => $method->handling_fee_amount,
            'handlingFeeAmountType' => $method->handling_fee_amount_type,
        ]);
    }

    public function testConnection(int $methodId): JsonResponse
    {
        [$method, $error] = $this->resolveMethod($methodId);
        if ($error) return $error;

        // The store's global account: verified once for every zone; a
        // successful reconnect restores the zones enabled before the last
        // disconnect (FedexAccountService). Never one zone alone: the branch
        // below is only for a tenant without the fedex_accounts table.
        if ($this->accounts()->available()) {
            $result = $this->accounts()->verifyAndConnect((int) $method->store_id);

            return response()->json(['success' => $result['success'], 'message' => $result['message']]);
        }

        $config = $method->fedexConfiguration;
        if (!$config) return response()->json(['success' => false, 'message' => 'No FedEx configuration found.'], 400);

        $this->authService->clearToken($config);
        $result = $this->rateService->testConnection($config);
        $config->update(['is_connected' => $result['success']]);
        return response()->json(ApiCase::toCamel($result));
    }

    public function disconnect(int $methodId): JsonResponse
    {
        [$method, $error] = $this->resolveMethod($methodId);
        if ($error) return $error;

        // The store's global account: disconnecting it disables FedEx in
        // every zone (their enabled state is kept for the reconnect).
        if ($this->accounts()->available()) {
            $result = $this->accounts()->disconnect((int) $method->store_id);

            return response()->json(['success' => $result['success'], 'message' => $result['message']]);
        }

        $config = $method->fedexConfiguration;
        if ($config) {
            $this->authService->clearToken($config);
            $config->update(['is_connected' => false]);
        }
        return response()->json(['success' => true, 'message' => 'FedEx disconnected successfully.']);
    }

    /**
     * GET + POST dono support
     * GET  /fedex-config/get-quote/3?destinationCountry=US&destinationState=CA&destinationZip=90210&packageWeight=1
     * POST /fedex-config/get-quote/3  {body}
     *
     * Origin address database (store_shipping_address) se aata hai
     */
    public function getQuote(Request $request, int $methodId): JsonResponse
    {
        [$method, $error] = $this->resolveMethod($methodId);
        if ($error) return $error;

        $config = $method->fedexConfiguration;
        if (!$config || !$config->is_connected) return response()->json(['success' => false, 'message' => 'FedEx is not connected.'], 400);

        $validated = validator(ApiCase::camelInput($request->all()), [
            'destinationCountry' => 'required|string|max:5',
            'destinationState' => 'sometimes|string|max:5',
            'destinationZip' => 'sometimes|string|max:20',
            'packageWeight' => 'required|numeric|min:0.01',
            'packageValue' => 'sometimes|numeric|min:0',
            'packageLength' => 'sometimes|numeric|min:0',
            'packageWidth' => 'sometimes|numeric|min:0',
            'packageHeight' => 'sometimes|numeric|min:0',
        ])->validate();

        // Origin from database pickup address
        $storeAddress = StoreShippingAddress::getActive();
        $originPostal = $storeAddress ? $storeAddress->postal_code : config('shipping.origin_postal_code', '91723');
        $originCountry = $storeAddress ? $storeAddress->country_code : config('shipping.origin_country_code', 'US');
        $originState = $storeAddress ? $storeAddress->state_code : config('shipping.origin_state', 'CA');
        $originCity = $storeAddress ? $storeAddress->city : config('shipping.origin_city', 'Covina');

        // The merchant enters the test package in the store's units
        // (localization settings); FedExRateService converts once.
        $storeDimensions = \App\Models\LocalizationSetting::forStore((int) $method->store_id)['physical_dimensions'] ?? [];
        $weightUnit = \App\Services\Shipping\ShippingPackageBuilder::storeWeightUnit((int) $method->store_id);
        $lengthUnit = \App\Support\MeasurementUnits::lengthLabel($storeDimensions['length_unit'] ?? null)
            ?? \App\Support\MeasurementUnits::lengthLabel(\App\Models\LocalizationSetting::fallbackSettings()['physical_dimensions']['length_unit']);

        $shipmentData = [
            'origin_postal_code'       => $originPostal,
            'origin_country_code'      => $originCountry,
            'origin_state'             => $originState,
            'origin_city'              => $originCity,
            'destination_postal_code'  => $validated['destinationZip'] ?? '',
            'destination_country_code' => $validated['destinationCountry'],
            'destination_state'        => $validated['destinationState'] ?? null,
            'total_weight'             => $validated['packageWeight'],
            'weight_unit'              => $weightUnit,
            'package_length'           => $validated['packageLength'] ?? null,
            'package_width'            => $validated['packageWidth'] ?? null,
            'package_height'           => $validated['packageHeight'] ?? null,
            'dimension_unit'           => $lengthUnit,
            'package_value'            => $validated['packageValue'] ?? null,
        ];

        // FedExRateService keeps its snake_case shipment keys; only the response is converted.
        return response()->json(ApiCase::toCamel($this->rateService->getRates($config, $shipmentData)));
    }

    // ------------------------------------------------ store FedEx account

    /** GET fedex-config/get-account: the store's global FedEx account (no secrets). */
    public function showAccount(): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        return response()->json(['success' => true, 'data' => $this->accountData($this->accounts()->forStore((int) $storeId))]);
    }

    /**
     * POST fedex-config/connect-account: saves the credentials sent (optional)
     * and verifies the account with FedEx. Connect and reconnect.
     */
    public function connectAccount(Request $request): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }
        if (!$this->accounts()->available()) {
            return response()->json(['success' => false, 'message' => 'The store FedEx account is not available yet.'], 409);
        }

        $validated = validator($this->credentialInput($request), [
            'clientId' => 'sometimes|required|string|max:255',
            'clientSecret' => 'sometimes|required|string|max:255',
            'accountNumber' => 'sometimes|required|string|max:50',
            'apiBaseUrl' => 'sometimes|string|url|max:255',
            'wsKey' => 'sometimes|nullable|string|max:255',
            'wsPassword' => 'sometimes|nullable|string|max:255',
            'meterNumber' => 'sometimes|nullable|string|max:50',
        ])->validate();

        $credentials = ApiCase::toColumns($validated, array_intersect(self::FIELDS, self::ACCOUNT_COLUMNS));
        $result = $this->accounts()->connect((int) $storeId, $credentials);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => $this->accountData($this->accounts()->forStore((int) $storeId)),
        ], $result['success'] ? 200 : 422);
    }

    /** POST fedex-config/disconnect-account: disconnects FedEx for every zone. */
    public function disconnectAccount(): JsonResponse
    {
        $storeId = current_store_id();
        if (!$storeId) {
            return response()->json(['status' => false, 'message' => 'Store not selected or token invalid.'], 400);
        }

        $result = $this->accounts()->disconnect((int) $storeId);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
            'data' => $this->accountData($this->accounts()->forStore((int) $storeId)),
        ]);
    }

    /** Public view of the account: identifiers and status only. */
    private function accountData(?FedexAccount $account): ?array
    {
        if (!$account) {
            return null;
        }

        return [
            'isConnected' => (bool) $account->is_connected,
            'hasCredentials' => $account->hasCredentials(),
            'clientId' => $account->client_id,
            'accountNumber' => $account->account_number,
            'apiBaseUrl' => $account->api_base_url,
            'connectedAt' => $account->connected_at?->toIso8601String(),
            'disconnectedAt' => $account->disconnected_at?->toIso8601String(),
        ];
    }

    private function accounts(): FedexAccountService
    {
        return app(FedexAccountService::class);
    }

    public function availableServices(): JsonResponse
    {
        return response()->json(['success' => true, 'services' => FedexConfiguration::allServiceCodes(), 'pickupTypes' => FedexConfiguration::validPickupTypes()]);
    }

    public function quoteLogs(Request $request, int $methodId): JsonResponse
    {
        [$method, $error] = $this->resolveMethod($methodId);
        if ($error) return $error;

        $config = $method->fedexConfiguration;
        if (!$config) return response()->json(['success' => true, 'data' => []]);
        $logs = $config->quoteLogs()->orderBy('created_at', 'desc')->limit($request->input('limit', 20))->get();
        return response()->json(['success' => true, 'data' => ApiCase::toCamel($logs)]);
    }
}
