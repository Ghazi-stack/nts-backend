<?php

namespace App\Services\FedEx;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\FedexConfiguration;
use App\Support\MeasurementUnits;
use App\Models\FedexQuoteLog;
use Carbon\Carbon;

class FedExRateService
{
    protected FedExAuthService $authService;

    public function __construct(FedExAuthService $authService)
    {
        $this->authService = $authService;
    }

    /**
     * Get real-time FedEx rates for a shipment.
     *
     * One FedEx request is made for each enabled service.
     *
     * Example:
     * GROUND_HOME_DELIVERY
     * FEDEX_2_DAY
     * STANDARD_OVERNIGHT
     * etc.
     */
    public function getRates(
        FedexConfiguration $config,
        array $shipmentData,
        ?string $preferredCurrency = null,
        ?array $onlyServices = null
    ): array {
        $token = $this->authService->getAccessToken($config);

        if (!$token) {
            Log::error('FedEx authentication failed', [
                'config_id' => $config->id,
            ]);

            return [
                'success' => false,
                'error'   => 'Failed to authenticate with FedEx API.',
                'rates'   => [],
            ];
        }

        /*
         * Only ACCOUNT and LIST are supported by the configuration.
         */
        $rateType = strtoupper((string) ($config->rate_type ?? 'ACCOUNT'));

        if (!in_array($rateType, ['ACCOUNT', 'LIST'], true)) {
            $rateType = 'ACCOUNT';
        }

        /*
         * enabled_services contains the exact FedEx service codes that
         * should be requested. We intentionally make one request per
         * enabled service because this is the request pattern proven to
         * work with the current FedEx sandbox account.
         */
        $enabledServices = $config->enabled_services ?? [];

        if (is_string($enabledServices)) {
            $decoded = json_decode($enabledServices, true);
            $enabledServices = is_array($decoded) ? $decoded : [];
        }

        $enabledServices = array_values(
            array_filter(
                array_map(
                    static fn ($service) => strtoupper(trim((string) $service)),
                    $enabledServices
                )
            )
        );

        if ($onlyServices !== null) {
            $wanted = array_map(static fn ($service) => strtoupper(trim((string) $service)), $onlyServices);
            $enabledServices = array_values(array_intersect($enabledServices, $wanted));
            if ($enabledServices === []) {
                return [
                    'success' => false,
                    'error'   => 'The requested FedEx service is not enabled.',
                    'rates'   => [],
                ];
            }
        }

        if (empty($enabledServices)) {
            Log::warning('No FedEx services are enabled', [
                'config_id' => $config->id,
            ]);

            return [
                'success' => false,
                'error'   => 'No FedEx services are enabled.',
                'rates'   => [],
            ];
        }

        // Only the merchant's services that FedEx offers on this route
        // (domestic vs international, residential vs business): FedEx
        // rejects the others (SERVICETYPE.NOT.ALLOWED,
        // RECIPIENT.COUNTRY.UNSERVICED, RECIPIENT.ADDRESSRESIDENTIAL.INVALID).
        $routeServices = $this->servicesForRoute($config, $shipmentData, $enabledServices);

        if ($routeServices === []) {
            Log::info('No enabled FedEx service is offered on this route', [
                'config_id' => $config->id,
                'origin_country_code' => $this->originCountry($shipmentData),
                'destination_country_code' => $this->destinationCountry($shipmentData),
                'enabled_services' => $enabledServices,
            ]);

            return [
                'success' => false,
                'error'   => 'None of the enabled FedEx services is offered for this destination.',
                'rates'   => [],
            ];
        }

        $enabledServices = $routeServices;

        // Weights are converted from the package's unit (the store's
        // configured unit) to LB or KG; an unknown unit is never relabelled.
        if (MeasurementUnits::carrierWeightUnit((string) ($shipmentData['weight_unit'] ?? '')) === null) {
            Log::warning('FedEx rates skipped: unknown package weight unit', [
                'config_id' => $config->id,
                'weight_unit' => $shipmentData['weight_unit'] ?? null,
            ]);

            return [
                'success' => false,
                'error'   => 'The package weight unit is not supported for FedEx rates.',
                'rates'   => [],
            ];
        }

        // International rating requires customs commodities built from the
        // cart's products. Never invented: without them nothing is sent.
        if ($this->isInternational($shipmentData)) {
            $customs = $this->customsCommodities($shipmentData);

            if ($customs['missing'] !== []) {
                Log::warning('FedEx international rates need product customs information', [
                    'config_id' => $config->id,
                    'destination_country_code' => $this->destinationCountry($shipmentData),
                    'missing' => $customs['missing'],
                ]);

                return [
                    'success' => false,
                    'error'   => 'Customs information is missing for international FedEx rates: '
                        . $this->describeMissingCustoms($customs['missing']),
                    'rates'   => [],
                ];
            }

            $shipmentData['customs_commodities'] = $customs['commodities'];
        }

        $allRates = [];
        $errors = [];
        // Currencies FedEx accepts for this account and shipment, from
        // CURRENCY.TYPE.INVALID answers (CURRENCY_CODE_LIST).
        $allowedCurrencies = [];

        // One request per enabled service (the request pattern proven with
        // FedEx), sent concurrently: the slowest service, not the sum of
        // all of them, decides how long a quote takes.
        $payloads = [];
        foreach ($enabledServices as $serviceType) {
            try {
                $payloads[$serviceType] = $this->buildRateRequestPayload(
                    $config,
                    $shipmentData,
                    $serviceType,
                    $preferredCurrency
                );
            } catch (\Throwable $e) {
                $this->recordServiceException($config, $shipmentData, $serviceType, $e, $errors);
            }
        }

        $url = rtrim(
            (string) $config->api_base_url,
            '/'
        ) . '/rate/v1/rates/quotes';

        // Successful quotes of the identical request (same store, account,
        // service and payload) are reused for a short time, so one checkout
        // (rate list, order-calculate, order creation) asks FedEx once per
        // service. Only services without a valid cached quote are requested.
        $cacheTtl = self::rateCacheSeconds();
        $cacheKeys = [];
        foreach ($payloads as $serviceType => $payload) {
            $cacheKeys[$serviceType] = $this->rateCacheKey($config, (string) $serviceType, $payload, $preferredCurrency);
            $cached = $cacheTtl > 0 ? $this->cachedRates($cacheKeys[$serviceType]) : null;
            if ($cached !== null) {
                array_push($allRates, ...$cached);
                unset($payloads[$serviceType]);
            }
        }

        $responses = $payloads === [] ? [] : Http::pool(function ($pool) use ($payloads, $token, $url) {
            $requests = [];
            foreach ($payloads as $serviceType => $payload) {
                $requests[] = $pool->as((string) $serviceType)
                    ->withToken($token)
                    ->acceptJson()
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'X-locale' => 'en_US',
                        'x-customer-transaction-id' =>
                            'rate_' . uniqid('', true),
                    ])
                    ->timeout(self::timeoutSeconds())
                    ->connectTimeout(self::connectTimeoutSeconds())
                    ->post($url, $payload);
            }

            return $requests;
        });

        foreach ($payloads as $serviceType => $payload) {
            try {
                $response = $responses[(string) $serviceType] ?? null;
                if ($response instanceof \Throwable) {
                    throw $response;
                }
                if (!$response instanceof \Illuminate\Http\Client\Response) {
                    throw new \RuntimeException('FedEx returned no response.');
                }

                $responseData = $response->json();

                // Log::info('FedEx Rate API response', [
                //     'config_id' => $config->id,
                //     'service' => $serviceType,
                //     'status' => $response->status(),
                //     'response' => $responseData,
                // ]);

                $successful = $response->successful()
                    && isset($responseData['output']['rateReplyDetails']);

                $this->logQuote(
                    $config,
                    $shipmentData,
                    $responseData,
                    $successful,
                    $successful
                        ? null
                        : $this->extractErrorMessage($responseData)
                );

                if (!$successful) {
                    $errorMessage = $this->extractErrorMessage($responseData);
                    $allowedCurrencies = array_values(array_unique(array_merge(
                        $allowedCurrencies,
                        self::allowedCurrenciesFromErrors(is_array($responseData) ? $responseData : [])
                    )));

                    $errors[] = [
                        'service' => $serviceType,
                        'error' => $errorMessage,
                    ];

                    Log::error('FedEx Rate API error', [
                        'config_id' => $config->id,
                        'service' => $serviceType,
                        'http_status' => $response->status(),
                        'error' => $errorMessage,
                        'response' => $responseData,
                    ]);

                    /*
                     * IMPORTANT:
                     * One unavailable FedEx service must not prevent
                     * other enabled services from being returned.
                     */
                    continue;
                }

                $rates = $this->parseRateResponse(
                    $responseData,
                    $config,
                    $preferredCurrency
                );

                $serviceRates = [];
                foreach ($rates as $rate) {
                    /*
                     * Because this request was made for one service,
                     * protect against an unexpected response containing
                     * a different service.
                     */
                    if (
                        isset($rate['service_type']) &&
                        strtoupper((string) $rate['service_type'])
                            !== $serviceType
                    ) {
                        continue;
                    }

                    $allRates[] = $rate;
                    $serviceRates[] = $rate;
                }

                // Only a successful quote with rates is kept (never an
                // error, a 503 or an empty answer).
                if ($cacheTtl > 0 && $serviceRates !== []) {
                    $this->cacheRates($cacheKeys[$serviceType], $serviceRates, $cacheTtl);
                }

            } catch (\Throwable $e) {
                $this->recordServiceException($config, $shipmentData, (string) $serviceType, $e, $errors);
            }
        }

        usort(
            $allRates,
            static fn ($a, $b) =>
                ((float) ($a['total_charge'] ?? 0))
                <=>
                ((float) ($b['total_charge'] ?? 0))
        );

        /*
         * At least one FedEx service succeeded.
         */
        if (!empty($allRates)) {
            return [
                'success' => true,
                'error' => null,
                'rates' => $allRates,
            ];
        }

        /*
         * Every enabled service failed.
         */
        $errorMessage = 'FedEx did not return any shipping rates.';

        if (!empty($errors)) {
            $errorMessage = implode(
                ' | ',
                array_map(
                    static function ($item) {
                        return ($item['service'] ?? 'UNKNOWN')
                            . ': '
                            . ($item['error'] ?? 'Unknown error');
                    },
                    $errors
                )
            );
        }

        return [
            'success' => false,
            'error' => $errorMessage,
            'rates' => [],
            // ISO codes FedEx named as the only valid currencies for this
            // account / shipment (empty when no currency error occurred).
            'allowedCurrencies' => $allowedCurrencies,
            'requestedCurrency' => $preferredCurrency !== null ? strtoupper($preferredCurrency) : null,
        ];
    }

    /**
     * The ISO currency codes a CURRENCY.TYPE.INVALID error lists as valid
     * (its CURRENCY_CODE_LIST parameter, or the same list in the message).
     * Other errors (freight minimum weight, unserviced route, ...) list none.
     *
     * @return array<int, string>
     */
    public static function allowedCurrenciesFromErrors(array $responseData): array
    {
        $codes = [];
        foreach ((array) ($responseData['errors'] ?? []) as $error) {
            if (!is_array($error) || strtoupper((string) ($error['code'] ?? '')) !== 'CURRENCY.TYPE.INVALID') {
                continue;
            }
            $lists = [];
            foreach ((array) ($error['parameterList'] ?? []) as $parameter) {
                if (is_array($parameter) && str_contains(strtoupper((string) ($parameter['key'] ?? '')), 'CURRENCY')) {
                    $lists[] = (string) ($parameter['value'] ?? '');
                }
            }
            if (preg_match('/CURRENCY_CODE_LIST\W+([A-Z ,;|]+)/', strtoupper((string) ($error['message'] ?? '')), $match)) {
                $lists[] = $match[1];
            }
            foreach ($lists as $list) {
                foreach (preg_split('/[^A-Z]+/', strtoupper($list)) ?: [] as $code) {
                    // Only real currency codes (never other words of the message).
                    if (strlen($code) === 3 && self::supportsCurrency(self::isoCurrencyCode($code))) {
                        $codes[] = self::isoCurrencyCode($code);
                    }
                }
            }
        }

        return array_values(array_unique($codes));
    }

    /** Seconds a FedEx rate request may take (FEDEX_RATE_TIMEOUT). */
    public static function timeoutSeconds(): int
    {
        return max(1, (int) config('services.fedex.rate_timeout', 15));
    }

    /** Seconds a successful rate quote is reused (FEDEX_RATE_CACHE_TTL; 0 = off). */
    public static function rateCacheSeconds(): int
    {
        return max(0, (int) config('services.fedex.rate_cache_ttl', 120));
    }

    /**
     * Cache key of one service quote. Isolated per tenant database and store
     * (legacy store ID) and per FedEx configuration and credentials, and
     * covering every rating input: the request payload (account, shipper and
     * recipient addresses, weights, dimensions, declared value, currency,
     * customs, service, rate type) and the currency the rates are read in.
     * A saved configuration change (updated_at) starts a new key.
     */
    private function rateCacheKey(FedexConfiguration $config, string $serviceType, array $payload, ?string $preferredCurrency): string
    {
        try {
            $tenantDatabase = (string) \Illuminate\Support\Facades\DB::connection('tenant')->getDatabaseName();
        } catch (\Throwable) {
            $tenantDatabase = '';
        }
        try {
            $storeId = (string) (current_store_id() ?? '');
        } catch (\Throwable) {
            $storeId = '';
        }

        return 'fedex_rates_' . hash('sha256', json_encode([
            $tenantDatabase,
            $storeId,
            $config->getKey(),
            (string) $config->updated_at,
            (string) $config->api_base_url,
            (string) $config->client_id,
            (string) $config->account_number,
            strtoupper((string) ($config->rate_type ?? '')),
            strtoupper($serviceType),
            strtoupper((string) $preferredCurrency),
            $payload,
        ]));
    }

    /** A cached quote's rates, or null (none, invalid, or the cache is unavailable). */
    private function cachedRates(string $key): ?array
    {
        try {
            $rates = Cache::get($key);
        } catch (\Throwable $e) {
            Log::warning('FedEx rate cache unavailable', ['error' => $e->getMessage()]);

            return null;
        }

        return is_array($rates) && $rates !== [] ? $rates : null;
    }

    private function cacheRates(string $key, array $rates, int $ttl): void
    {
        try {
            Cache::put($key, $rates, now()->addSeconds($ttl));
        } catch (\Throwable $e) {
            // A cache outage never breaks a quote.
            Log::warning('FedEx rate cache unavailable', ['error' => $e->getMessage()]);
        }
    }

    /** Seconds to connect to FedEx (FEDEX_CONNECT_TIMEOUT). */
    public static function connectTimeoutSeconds(): int
    {
        return max(1, (int) config('services.fedex.connect_timeout', 5));
    }

    /** One service failed: logged and recorded, the others are still returned. */
    private function recordServiceException(FedexConfiguration $config, array $shipmentData, string $serviceType, \Throwable $e, array &$errors): void
    {
        $errors[] = [
            'service' => $serviceType,
            'error' => $e->getMessage(),
        ];

        Log::error('FedEx Rate API exception', [
            'config_id' => $config->id,
            'service' => $serviceType,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);

        $this->logQuote(
            $config,
            $shipmentData,
            null,
            false,
            $e->getMessage()
        );
    }

    /**
     * Build the FedEx Rate API request payload.
     *
     * This intentionally follows the payload structure proven to work
     * in the FedEx sandbox/Postman request.
     */
    protected function buildRateRequestPayload(
        FedexConfiguration $config,
        array $data,
        string $serviceType,
        ?string $preferredCurrency = null
    ): array {
        $pickupType = $this->mapPickupType(
            $config->dropoff_type
        );

        $rateType = strtoupper(
            (string) ($config->rate_type ?? 'ACCOUNT')
        );

        if (!in_array($rateType, ['ACCOUNT', 'LIST'], true)) {
            $rateType = 'ACCOUNT';
        }

        // FedEx defines recipient.address.residential as a boolean. A
        // "true"/"false" string is not a boolean, so it was not read as a
        // residential designation (RECIPIENT.ADDRESSRESIDENTIAL.INVALID
        // for Ground Home Delivery).
        $residential = $this->isResidential($config);

        // The package weight is in the store's unit (weight_unit); FedEx
        // takes LB or KG: oz/lbs are sent in LB, g/kg/tonnes in KG.
        $storeWeightUnit = (string) ($data['weight_unit'] ?? '');
        $weightUnit = MeasurementUnits::carrierWeightUnit($storeWeightUnit);
        if ($weightUnit === null) {
            throw new \InvalidArgumentException('Unsupported package weight unit: ' . $storeWeightUnit);
        }

        $totalWeight = MeasurementUnits::toCarrierWeight((float) ($data['total_weight'] ?? 0), $storeWeightUnit);

        /*
         * FedEx sandbox's successful request used:
         *
         * "value": "8"
         *
         * Use a string here to closely match the working request.
         */
        $weightValue = $this->formatFedexNumber($totalWeight);

        $payload = [
            'accountNumber' => [
                'value' => (string) $config->account_number,
            ],

            'rateRequestControlParameters' => [
                'returnTransitTimes' => true,
            ],

            'requestedShipment' => [
                'shipper' => [
                    'address' => [
                        'postalCode' => (string) (
                            $data['origin_postal_code'] ?? ''
                        ),
                        'countryCode' => strtoupper(
                            (string) (
                                $data['origin_country_code'] ?? 'US'
                            )
                        )
                    ],
                ],

                'recipient' => [
                    'address' => [
                        'postalCode' => (string) (
                            $data['destination_postal_code'] ?? ''
                        ),
                        'countryCode' => strtoupper(
                            (string) (
                                $data['destination_country_code'] ?? 'US'
                            )
                        ),
                        'residential' => $residential,
                    ],
                ],

                // The merchant's service code, as FedEx's REST API names it.
                'serviceType' => $this->requestServiceCode($serviceType),

                'pickupType' => $pickupType,

                // 'rateRequestType' => [
                //     $rateType,
                // ],

                'rateRequestType' => $preferredCurrency
                    ? array_values(array_unique([$rateType, 'PREFERRED']))
                    : [$rateType],

                'preferredCurrency' => $preferredCurrency
                    ? strtoupper($preferredCurrency)
                    : null,

                // The merchant's packaging type (FedEx Package Types);
                // removed below when it is not a FedEx value.
                'packagingType' => strtoupper(trim((string) $config->packaging_type)),

                'requestedPackageLineItems' => [
                    $this->buildPackageLineItem(
                        $config,
                        $data,
                        $weightUnit,
                        $weightValue,
                        strtoupper($serviceType)
                    ),
                ],
            ],
        ];

        if (empty($preferredCurrency)) {
            unset($payload['requestedShipment']['preferredCurrency']);
        }

        if (!in_array($payload['requestedShipment']['packagingType'], self::PACKAGING_TYPES, true)) {
            unset($payload['requestedShipment']['packagingType']);
        }

        // Countries without postal codes (e.g. Hong Kong, United Arab
        // Emirates) are quoted with country only: no empty postalCode.
        if (trim($payload['requestedShipment']['recipient']['address']['postalCode']) === '') {
            unset($payload['requestedShipment']['recipient']['address']['postalCode']);
        }

        // State/province of a US or Canadian recipient (2-letter code), as
        // BigCommerce sends the shopper's address: FedEx checks it against
        // the postal code, so a state that does not match the ZIP gets no
        // FedEx rate. The shipper (store origin) is sent as before, without
        // a state, so an origin address saved with a mismatched state never
        // stops every FedEx rate of the store.
        $recipientState = $this->fedexStateCode(
            $payload['requestedShipment']['recipient']['address']['countryCode'],
            $data['destination_state'] ?? null
        );
        if ($recipientState !== null) {
            $payload['requestedShipment']['recipient']['address']['stateOrProvinceCode'] = $recipientState;
        }

        // International shipments: customs commodity data, required by
        // FedEx for international rating (RATE.CUSTOMCLEARANCEDETAIL.INVALID).
        if (!empty($data['customs_commodities'])) {
            $payload['requestedShipment']['customsClearanceDetail'] = [
                'commodities' => array_values($data['customs_commodities']),
            ];
        }

        return $payload;
    }

    /**
     * FedEx currency codes that differ from ISO 4217 (FedEx API Reference,
     * Currency Codes). The ISO code of these currencies is accepted only as
     * a preferred currency, so monetary values (customs and declared values)
     * use the FedEx code.
     */
    private const FEDEX_CURRENCY_CODES = [
        'ARS' => 'ARN', 'KYD' => 'CID', 'CLP' => 'CHP', 'DOP' => 'RDD', 'XCD' => 'ECD',
        'GBP' => 'UKL', 'JMD' => 'JAD', 'JPY' => 'JYE', 'KWD' => 'KUD', 'MXN' => 'NMP',
        'TWD' => 'NTD', 'SGD' => 'SID', 'KRW' => 'WON', 'CHF' => 'SFR', 'AED' => 'DHS',
    ];

    /** ISO codes of the currencies FedEx supports (FedEx API Reference, Currency Codes). */
    private const FEDEX_CURRENCIES = [
        'ANG', 'ARS', 'AWG', 'AUD', 'BSD', 'BHD', 'BBD', 'BMD', 'BRL', 'BND', 'BGN', 'CAD', 'KYD',
        'CLP', 'CNY', 'COP', 'CRC', 'EUR', 'CZK', 'DKK', 'DOP', 'XCD', 'EGP', 'GBP', 'GTQ', 'HKD',
        'HUF', 'INR', 'IDR', 'ILS', 'JMD', 'JPY', 'KZT', 'KES', 'KWD', 'LYD', 'MOP', 'MYR', 'MUR',
        'MZN', 'MXN', 'TWD', 'TRY', 'NZD', 'NOK', 'PKR', 'PAB', 'PHP', 'PLN', 'RON', 'RUB', 'SAR',
        'SGD', 'SBD', 'ZAR', 'KRW', 'SEK', 'CHF', 'THB', 'TOP', 'TTD', 'UGX', 'AED', 'USD', 'UYU',
        'VEF', 'VND', 'WST',
    ];

    /** FedEx Package Types (FedEx API Reference). */
    private const PACKAGING_TYPES = [
        'YOUR_PACKAGING', 'FEDEX_ENVELOPE', 'FEDEX_BOX', 'FEDEX_EXTRA_SMALL_BOX', 'FEDEX_SMALL_BOX',
        'FEDEX_MEDIUM_BOX', 'FEDEX_LARGE_BOX', 'FEDEX_EXTRA_LARGE_BOX', 'FEDEX_10KG_BOX',
        'FEDEX_25KG_BOX', 'FEDEX_PAK', 'FEDEX_TUBE',
    ];

    /**
     * Stored service codes that FedEx's REST API names differently (FedEx
     * API Reference, Service Types: FedEx International Priority is
     * FEDEX_INTERNATIONAL_PRIORITY). Requests use the FedEx code; rates are
     * returned under the merchant's code.
     */
    private const SERVICE_REQUEST_CODES = [
        'INTERNATIONAL_PRIORITY' => 'FEDEX_INTERNATIONAL_PRIORITY',
    ];

    /** Whether FedEx supports this ISO currency. */
    public static function supportsCurrency(?string $isoCode): bool
    {
        return in_array(strtoupper(trim((string) $isoCode)), self::FEDEX_CURRENCIES, true);
    }

    /** The FedEx code of an ISO currency, for monetary values (GBP -> UKL). */
    public static function fedexCurrencyCode(string $isoCode): string
    {
        $isoCode = strtoupper(trim($isoCode));

        return self::FEDEX_CURRENCY_CODES[$isoCode] ?? $isoCode;
    }

    /** The ISO code of a currency FedEx returns (UKL -> GBP). */
    public static function isoCurrencyCode(string $code): string
    {
        $code = strtoupper(trim($code));
        $iso = array_search($code, self::FEDEX_CURRENCY_CODES, true);

        return $iso === false ? $code : $iso;
    }

    /** The service code sent to FedEx for a stored service code. */
    protected function requestServiceCode(string $serviceType): string
    {
        $serviceType = strtoupper(trim($serviceType));

        return self::SERVICE_REQUEST_CODES[$serviceType] ?? $serviceType;
    }

    /** The merchant's enabled code for a service FedEx returned. */
    protected function configuredServiceCode(string $serviceType, array $enabledServices): string
    {
        if (in_array($serviceType, $enabledServices, true)) {
            return $serviceType;
        }
        foreach ($enabledServices as $enabled) {
            if ($this->requestServiceCode($enabled) === $serviceType) {
                return $enabled;
            }
        }

        return $serviceType;
    }

    /** Services FedEx offers only to residential addresses. */
    private const RESIDENTIAL_ONLY_SERVICES = ['GROUND_HOME_DELIVERY'];

    /** Services offered only within the United States. */
    private const US_DOMESTIC_ONLY_SERVICES = ['GROUND_HOME_DELIVERY', 'SMART_POST'];

    /** Services that do not accept a declared value. */
    private const NO_DECLARED_VALUE_SERVICES = ['SMART_POST'];

    /** Country pairs where FedEx Ground ships across the border (International Ground). */
    private const CROSS_BORDER_GROUND = [['US', 'CA'], ['CA', 'US']];

    /** Whether a service code is a FedEx international service. */
    protected function isInternationalService(string $serviceType): bool
    {
        $serviceType = strtoupper($serviceType);

        return str_starts_with($serviceType, 'INTERNATIONAL_')
            || str_starts_with($serviceType, 'FEDEX_INTERNATIONAL_')
            || str_starts_with($serviceType, 'EUROPE_FIRST_')
            || str_starts_with($serviceType, 'INTL_');
    }

    /**
     * The enabled services FedEx offers on this route, in their configured
     * order:
     *  - international shipment: international services only, plus FedEx
     *    Ground between the US and Canada (FedEx International Ground);
     *  - domestic shipment: domestic services only; Ground Home Delivery
     *    and FedEx Ground Economy (SMART_POST) only within the US;
     *  - Ground Home Delivery only to a residential destination
     *    (RECIPIENT.ADDRESSRESIDENTIAL.INVALID otherwise).
     * Anything else FedEx still rejects for this route fails on its own;
     * the other services are still returned.
     *
     * @param array<int, string> $services
     * @return array<int, string>
     */
    protected function servicesForRoute(FedexConfiguration $config, array $data, array $services): array
    {
        $origin = $this->originCountry($data);
        $destination = $this->destinationCountry($data);
        $international = $origin !== $destination;
        $residential = $this->isResidential($config);

        return array_values(array_filter($services, function (string $service) use ($origin, $destination, $international, $residential) {
            if ($international) {
                if ($this->isInternationalService($service)) {
                    return true;
                }

                return $service === 'FEDEX_GROUND'
                    && in_array([$origin, $destination], self::CROSS_BORDER_GROUND, true);
            }

            if ($this->isInternationalService($service)) {
                return false;
            }

            if (in_array($service, self::US_DOMESTIC_ONLY_SERVICES, true) && $origin !== 'US') {
                return false;
            }

            if (in_array($service, self::RESIDENTIAL_ONLY_SERVICES, true)) {
                return $residential;
            }

            return true;
        }));
    }

    /**
     * The destination type saved in this FedEx configuration (dashboard:
     * Residential or Commercial). Only RESIDENTIAL is residential; the
     * column's own default is COMMERCIAL.
     */
    protected function isResidential(FedexConfiguration $config): bool
    {
        return strtoupper(trim((string) $config->destination_type)) === 'RESIDENTIAL';
    }

    /** A US or Canadian 2-letter state/province code ("CA", "US-CA"), else null. */
    protected function fedexStateCode(string $countryCode, mixed $state): ?string
    {
        if (!in_array($countryCode, ['US', 'CA'], true) || !is_string($state)) {
            return null;
        }
        $state = strtoupper(trim($state));
        if (str_starts_with($state, $countryCode . '-')) {
            $state = substr($state, 3);
        }

        return preg_match('/\A[A-Z]{2}\z/', $state) ? $state : null;
    }

    protected function originCountry(array $data): string
    {
        return strtoupper(trim((string) ($data['origin_country_code'] ?? 'US')));
    }

    protected function destinationCountry(array $data): string
    {
        return strtoupper(trim((string) ($data['destination_country_code'] ?? 'US')));
    }

    protected function isInternational(array $data): bool
    {
        return $this->originCountry($data) !== $this->destinationCountry($data);
    }

    /**
     * FedEx customs commodities for the carrier-shipped products, from the
     * product records only (ShippingPackageBuilder items):
     *  - description: commodity_description, else the product name;
     *  - countryOfManufacture: the product's country_of_origin, else the
     *    store's default country (localization country.country_code);
     *    required by FedEx;
     *  - harmonizedCode: the product's HS code for the destination country,
     *    else its default HS code; optional (FedEx uses it for duty
     *    estimates only), so omitted when the product has none;
     *  - quantity / quantityUnits, unitPrice, customsValue (line total) and
     *    weight (line weight), in the package's currency and weight unit.
     * A product without a description (and name), or without a country when
     * the store has no valid default country, is reported in `missing`.
     *
     * @return array{commodities: array<int, array>, missing: array<int, array{productId: int|null, fields: array<int, string>}>}
     */
    protected function customsCommodities(array $data): array
    {
        $items = $data['customs_items'] ?? null;

        if (!is_array($items) || $items === []) {
            return ['commodities' => [], 'missing' => [['productId' => null, 'fields' => ['products']]]];
        }

        // Amounts are in the order currency (value_currency), sent with its
        // FedEx code; weights are converted from the store's unit.
        $currency = self::fedexCurrencyCode((string) ($data['value_currency'] ?? ''));
        $storeWeightUnit = (string) ($data['weight_unit'] ?? '');
        $weightUnit = MeasurementUnits::carrierWeightUnit($storeWeightUnit);
        $destination = $this->destinationCountry($data);
        // The store's default country (localization country.country_code)
        // for a product without its own country of origin.
        $storeCountry = strtoupper(trim((string) ($data['default_country_of_origin'] ?? '')));
        $storeCountry = preg_match('/^[A-Z]{2}$/', $storeCountry) ? $storeCountry : null;
        $commodities = [];
        $missing = [];

        foreach ($items as $item) {
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($quantity < 1) {
                continue;
            }

            $productId = isset($item['product_id']) ? (int) $item['product_id'] : null;
            $description = trim((string) ($item['commodity_description'] ?? ''));
            if ($description === '') {
                $description = trim((string) ($item['name'] ?? ''));
            }
            $country = strtoupper(trim((string) ($item['country_of_origin'] ?? '')));
            if (!preg_match('/^[A-Z]{2}$/', $country) && $storeCountry !== null) {
                $country = $storeCountry;
            }

            $absent = [];
            if ($description === '') {
                $absent[] = 'commodityDescription';
            }
            if (!preg_match('/^[A-Z]{2}$/', $country)) {
                $absent[] = 'countryOfOrigin';
            }
            if ($absent !== []) {
                $missing[] = ['productId' => $productId, 'fields' => $absent];
                continue;
            }

            // Already rounded to the order currency's precision by the caller.
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            $lineTotal = (float) ($item['line_total'] ?? $unitPrice * $quantity);

            $commodity = [
                'description' => mb_substr($description, 0, 450),
                'name' => mb_substr($description, 0, 450),
                'quantity' => $quantity,
                'quantityUnits' => 'PCS',
                'unitPrice' => ['amount' => $unitPrice, 'currency' => $currency],
                'customsValue' => ['amount' => $lineTotal, 'currency' => $currency],
                'countryOfManufacture' => $country,
            ];

            $lineWeight = MeasurementUnits::toCarrierWeight((float) ($item['weight'] ?? 0), $storeWeightUnit);
            if ($weightUnit !== null && $lineWeight > 0) {
                $commodity['weight'] = ['units' => $weightUnit, 'value' => $lineWeight];
            }

            $harmonizedCode = $this->harmonizedCodeFor($item['hs_codes'] ?? null, $destination);
            if ($harmonizedCode !== null) {
                $commodity['harmonizedCode'] = $harmonizedCode;
            }

            $commodities[] = $commodity;
        }

        if ($commodities === [] && $missing === []) {
            $missing[] = ['productId' => null, 'fields' => ['products']];
        }

        return ['commodities' => $commodities, 'missing' => $missing];
    }

    /**
     * The product's HS code (products.hs_codes: [{country, code}]) for the
     * destination country, else its default code (no country, or "ALL").
     */
    protected function harmonizedCodeFor(mixed $hsCodes, string $destination): ?string
    {
        if (is_string($hsCodes)) {
            $hsCodes = json_decode($hsCodes, true);
        }
        if (!is_array($hsCodes)) {
            return null;
        }

        $default = null;
        foreach ($hsCodes as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $code = preg_replace('/[^0-9A-Za-z]/', '', (string) ($entry['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $country = strtoupper(trim((string) ($entry['country'] ?? '')));
            if ($country === $destination) {
                return $code;
            }
            if ($default === null && in_array($country, ['', 'ALL', '*', 'DEFAULT'], true)) {
                $default = $code;
            }
        }

        return $default;
    }

    /** "product 12: countryOfOrigin; product 14: commodityDescription, countryOfOrigin". */
    protected function describeMissingCustoms(array $missing): string
    {
        return implode('; ', array_map(
            static fn (array $entry) => ($entry['productId'] !== null ? 'product ' . $entry['productId'] : 'cart products')
                . ': ' . implode(', ', $entry['fields']),
            $missing
        ));
    }

    /**
     * Build a single package line item.
     *
     * Deliberately does NOT send groupPackageCount.
     */
    protected function buildPackageLineItem(
        FedexConfiguration $config,
        array $data,
        string $weightUnit,
        string $weightValue,
        ?string $serviceType = null
    ): array {
        $package = [
            'weight' => [
                'units' => $weightUnit,
                'value' => $weightValue,
            ],
        ];

        /*
         * Dimensions are only sent when all three values are available.
         *
         * This prevents 0 x 0 x 0 dimensions from being sent for products
         * that don't have dimensional data.
         */
        $length = $data['package_length'] ?? null;
        $width  = $data['package_width'] ?? null;
        $height = $data['package_height'] ?? null;

        if (
            $this->hasPositiveDimension($length) &&
            $this->hasPositiveDimension($width) &&
            $this->hasPositiveDimension($height)
        ) {
            // Dimensions are sent in the package's own length unit (the
            // store's configured unit, IN or CM), independently of the
            // weight unit: FedEx only requires one dimension unit across
            // all packages (RATE.PACKAGES.DIMENSION.UNIT.MISMATCH).
            $fromUnit = (string) ($data['dimension_unit'] ?? '');
            $dimUnit = MeasurementUnits::lengthLabel($fromUnit);
            $converted = [];
            foreach (['length' => $length, 'width' => $width, 'height' => $height] as $side => $value) {
                $converted[$side] = $dimUnit === null ? null : MeasurementUnits::convertLength((float) $value, $fromUnit, $dimUnit);
            }

            if ($dimUnit !== null && !in_array(null, $converted, true)) {
                $package['dimensions'] = [
                    'length' => max(1, (int) round($converted['length'])),
                    'width'  => max(1, (int) round($converted['width'])),
                    'height' => max(1, (int) round($converted['height'])),
                    'units'  => $dimUnit,
                ];
            }
        }

        /*
         * Declared value is optional and controlled by the DB setting, and
         * only for services that accept one: FedEx Ground Economy
         * (SMART_POST) does not (DECLAREDVALUE.NOT.ALLOWED.FOR.SMARTPOST).
         * Its currency is the package value's own (the order currency,
         * with its FedEx code), the same as the customs value: FedEx
         * rejects a declared value whose currency differs from the customs
         * value's.
         */
        if (
            !empty($config->include_package_value) &&
            isset($data['package_value']) &&
            (float) $data['package_value'] > 0 &&
            !in_array(strtoupper((string) $serviceType), self::NO_DECLARED_VALUE_SERVICES, true)
        ) {
            $package['declaredValue'] = [
                'amount' => (float) $data['package_value'],
                'currency' => self::fedexCurrencyCode((string) ($data['value_currency'] ?? '')),
            ];
        }

        return $package;
    }

    /**
     * Parse FedEx rate response and filter by enabled services.
     */
    protected function parseRateResponse(
        array $responseData,
        FedexConfiguration $config,
        ?string $preferredCurrency = null
    ): array {
        $rates = [];

        $enabledServices = $config->enabled_services ?? [];

        if (is_string($enabledServices)) {
            $decoded = json_decode($enabledServices, true);
            $enabledServices = is_array($decoded) ? $decoded : [];
        }

        $enabledServices = array_map(
            static fn ($service) => strtoupper(trim((string) $service)),
            $enabledServices
        );

        $rateDetails = $responseData['output']['rateReplyDetails'] ?? [];

        $allServices = FedexConfiguration::allServiceCodes();

        foreach ($rateDetails as $detail) {
            $serviceType = strtoupper(
                (string) ($detail['serviceType'] ?? '')
            );

            if ($serviceType === '') {
                continue;
            }

            // A service requested under FedEx's code is returned under the
            // merchant's (INTERNATIONAL_PRIORITY).
            $serviceType = $this->configuredServiceCode($serviceType, $enabledServices);

            /*
             * Only configured services are allowed.
             */
            if (
                !empty($enabledServices) &&
                !in_array($serviceType, $enabledServices, true)
            ) {
                continue;
            }

            $serviceName =
                $detail['serviceName']
                ?? ($allServices[$serviceType] ?? $serviceType);

            $ratedDetails =
                $detail['ratedShipmentDetails'] ?? [];

            if (empty($ratedDetails)) {
                continue;
            }

            /*
             * Prefer the requested rate type.
             */
            $configuredRateType = strtoupper(
                (string) ($config->rate_type ?? 'ACCOUNT')
            );

            $bestRate = null;

            // foreach ($ratedDetails as $rated) {
            //     $responseRateType = strtoupper(
            //         (string) ($rated['rateType'] ?? '')
            //     );

            //     if (
            //         $configuredRateType === 'ACCOUNT' &&
            //         in_array(
            //             $responseRateType,
            //             [
            //                 'ACCOUNT',
            //                 'PAYOR_ACCOUNT_SHIPMENT',
            //                 'PAYOR_ACCOUNT_PACKAGE',
            //             ],
            //             true
            //         )
            //     ) {
            //         $bestRate = $rated;
            //         break;
            //     }

            //     if (
            //         $configuredRateType === 'LIST' &&
            //         in_array(
            //             $responseRateType,
            //             [
            //                 'LIST',
            //                 'PAYOR_LIST_SHIPMENT',
            //                 'PAYOR_LIST_PACKAGE',
            //             ],
            //             true
            //         )
            //     ) {
            //         $bestRate = $rated;
            //         break;
            //     }
            // }

            foreach ($ratedDetails as $rated) {
                $responseRateType = strtoupper(
                    (string) ($rated['rateType'] ?? '')
                );

                // FedEx codes (UKL) read as ISO codes (GBP).
                $responseCurrency = self::isoCurrencyCode(
                    (string) (
                        $rated['currency']
                        ?? $rated['shipmentRateDetail']['currency']
                        ?? ''
                    )
                );

                // If a preferred currency was requested, select a rate
                // only when FedEx actually returned that currency.
                if (
                    $preferredCurrency &&
                    $responseCurrency === strtoupper($preferredCurrency)
                ) {
                    $bestRate = $rated;
                    break;
                }

                // Otherwise preserve the existing ACCOUNT/LIST selection.
                if (
                    !$preferredCurrency &&
                    $configuredRateType === 'ACCOUNT' &&
                    in_array(
                        $responseRateType,
                        ['ACCOUNT', 'PAYOR_ACCOUNT_SHIPMENT', 'PAYOR_ACCOUNT_PACKAGE'],
                        true
                    )
                ) {
                    $bestRate = $rated;
                    break;
                }

                if (
                    !$preferredCurrency &&
                    $configuredRateType === 'LIST' &&
                    in_array(
                        $responseRateType,
                        ['LIST', 'PAYOR_LIST_SHIPMENT', 'PAYOR_LIST_PACKAGE'],
                        true
                    )
                ) {
                    $bestRate = $rated;
                    break;
                }
            }

            /*
             * Fallback to the first returned rate if FedEx uses another
             * response rateType representation.
             */
            if (!$bestRate) {
                $bestRate = $ratedDetails[0] ?? null;
            }

            if (!$bestRate) {
                continue;
            }

            $totalCharge =
                $bestRate['totalNetCharge']
                ?? $bestRate['totalNetFedExCharge']
                ?? $bestRate['netCharge']
                ?? 0;

            $currency = self::isoCurrencyCode((string) (
                $bestRate['currency']
                ?? $bestRate['shipmentRateDetail']['currency']
                ?? 'USD'
            ));

            /*
             * Collect surcharges.
             */
            $surcharges = [];

            foreach (
                $bestRate['shipmentRateDetail']['surCharges'] ?? []
                as $surcharge
            ) {
                $surcharges[] = [
                    'type' => $surcharge['type'] ?? '',
                    'description' => $surcharge['description'] ?? '',
                    'amount' => (float) (
                        $surcharge['amount'] ?? 0
                    ),
                ];
            }

            /*
             * Some FedEx responses use "surcharges" instead of
             * "surCharges".
             */
            if (empty($surcharges)) {
                foreach (
                    $bestRate['shipmentRateDetail']['surcharges'] ?? []
                    as $surcharge
                ) {
                    $surcharges[] = [
                        'type' => $surcharge['type'] ?? '',
                        'description' => $surcharge['description'] ?? '',
                        'amount' => (float) (
                            $surcharge['amount'] ?? 0
                        ),
                    ];
                }
            }

            /*
            * Transit / delivery information.
            *
            * FedEx may provide transitDays directly, but production
            * responses can also provide the committed delivery date
            * through commit.dateDetail.dayFormat and/or
            * operationalDetail.deliveryDate.
            */
            $transitDays = null;
            $deliveryDate = null;
            $deliveryDay = null;

            $commit = $detail['commit'] ?? [];
            $operationalDetail = $detail['operationalDetail'] ?? [];

            /*
            * Delivery date.
            *
            * Prefer operationalDetail.deliveryDate when available,
            * otherwise use commit.dateDetail.dayFormat.
            */
            $deliveryDate =
                $operationalDetail['deliveryDate']
                ?? $commit['dateDetail']['dayFormat']
                ?? null;

            /*
            * Delivery day.
            */
            $deliveryDay =
                $operationalDetail['deliveryDay']
                ?? $commit['dateDetail']['dayOfWeek']
                ?? null;

            /*
            * ---------------------------------------------------------
            * Transit days
            * ---------------------------------------------------------
            *
            * 1. First try FedEx's explicit transit information.
            * 2. If unavailable, calculate it from quoteDate -> deliveryDate.
            */

            /*
            * FedEx explicit transit time.
            *
            * Example:
            * "ONE_DAY"
            * "TWO_DAYS"
            * "THREE_DAYS"
            *
            * or:
            * "1 Business Day"
            */
            $transitValue =
                $commit['transitDays']['minimumTransitTime']
                ?? $commit['transitDays']['description']
                ?? $operationalDetail['transitTime']
                ?? null;

            if ($transitValue !== null) {
                $transitDays = $this->parseTransitDays($transitValue);
            }

            /*
            * Fallback:
            * Calculate transit days from FedEx quote date
            * to the committed delivery date.
            */
            if ($transitDays === null && $deliveryDate) {
                try {
                    $quoteDate = $responseData['quoteDate'] ?? null;

                    if ($quoteDate) {
                        $quote = \Carbon\Carbon::parse($quoteDate)->startOfDay();
                        $delivery = \Carbon\Carbon::parse($deliveryDate)->startOfDay();

                        $transitDays = $quote->diffInDays($delivery);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Unable to calculate FedEx transit days', [
                        'service' => $serviceType,
                        'quote_date' => $responseData['quoteDate'] ?? null,
                        'delivery_date' => $deliveryDate,
                        'transit_value' => $transitValue,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            /*
            * Format delivery date for US format.
            *
            * Example:
            * 2026-09-16T23:59:00
            * becomes:
            * 09/16/2026
            */
            if ($deliveryDate) {
                try {
                    $deliveryDate = \Carbon\Carbon::parse($deliveryDate)->format('m/d/Y');
                } catch (\Throwable $e) {
                    Log::warning('Unable to format FedEx delivery date', [
                        'service' => $serviceType,
                        'delivery_date' => $deliveryDate,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $rates[] = [
                'service_type' => $serviceType,

                'service_name' => $serviceName,

                'display_name' =>
                    trim((string) $config->display_name) !== ''
                        ? $config->display_name
                            . ' ('
                            . $serviceName
                            . ')'
                        : $serviceName,

                // FedEx quotes in the currency's minor unit; the caller
                // converts and rounds to the store currency's precision.
                'total_charge' => round(
                    (float) $totalCharge,
                    \App\Services\CurrencyConverter::providerExponent($currency)
                ),

                'currency' => $currency,

                'transit_days' => $transitDays,

                'delivery_date' => $deliveryDate,

                'delivery_day' => $deliveryDay,

                'surcharges' => $surcharges,

                'rate_type' =>
                    $bestRate['rateType']
                    ?? $configuredRateType,
            ];
        }

        usort(
            $rates,
            static fn ($a, $b) =>
                ((float) ($a['total_charge'] ?? 0))
                <=>
                ((float) ($b['total_charge'] ?? 0))
        );

        return $rates;
    }

    /**
     * Parse transit days from FedEx response.
     */
    protected function parseTransitDays($value): ?int
    {
        if ($value === null) {
            return null;
        }

        /*
        * Numeric value.
        */
        if (is_numeric($value)) {
            return (int) $value;
        }

        $value = strtoupper(trim((string) $value));

        /*
        * FedEx enum values.
        */
        $map = [
            'ONE_DAY' => 1,
            'TWO_DAYS' => 2,
            'THREE_DAYS' => 3,
            'FOUR_DAYS' => 4,
            'FIVE_DAYS' => 5,
            'SIX_DAYS' => 6,
            'SEVEN_DAYS' => 7,
            'EIGHT_DAYS' => 8,
            'NINE_DAYS' => 9,
            'TEN_DAYS' => 10,
            'ELEVEN_DAYS' => 11,
            'TWELVE_DAYS' => 12,
            'THIRTEEN_DAYS' => 13,
            'FOURTEEN_DAYS' => 14,
        ];

        if (isset($map[$value])) {
            return $map[$value];
        }

        /*
        * Handle strings such as:
        *
        * "1 Business Day"
        * "2 Business Days"
        * "3 Business Days"
        */
        if (preg_match('/\b(\d+)\s*(?:BUSINESS\s+)?DAYS?\b/i', $value, $matches)) {
            return (int) $matches[1];
        }

        /*
        * Handle "ONE DAY", "TWO DAYS", etc.
        */
        $wordMap = [
            'ONE DAY' => 1,
            'TWO DAYS' => 2,
            'THREE DAYS' => 3,
            'FOUR DAYS' => 4,
            'FIVE DAYS' => 5,
            'SIX DAYS' => 6,
            'SEVEN DAYS' => 7,
            'EIGHT DAYS' => 8,
            'NINE DAYS' => 9,
            'TEN DAYS' => 10,
            'ELEVEN DAYS' => 11,
            'TWELVE DAYS' => 12,
            'THIRTEEN DAYS' => 13,
            'FOURTEEN DAYS' => 14,
        ];

        return $wordMap[$value] ?? null;
    }

    /**
     * Extract error message from FedEx response.
     */
    protected function extractErrorMessage(array $responseData): string
    {
        if (isset($responseData['errors']) && is_array($responseData['errors'])) {
            $messages = [];

            foreach ($responseData['errors'] as $error) {
                $code = $error['code'] ?? '';
                $message = $error['message'] ?? 'Unknown error';

                $messages[] = trim(
                    $code !== ''
                        ? $code . ': ' . $message
                        : $message
                );
            }

            if (!empty($messages)) {
                return implode(' | ', $messages);
            }
        }

        if (
            isset($responseData['output']['alerts']) &&
            is_array($responseData['output']['alerts'])
        ) {
            $messages = [];

            foreach ($responseData['output']['alerts'] as $alert) {
                if (!empty($alert['message'])) {
                    $messages[] = $alert['message'];
                }
            }

            if (!empty($messages)) {
                return implode(' | ', $messages);
            }
        }

        return 'Unknown FedEx API error';
    }

    /**
     * Log quote to database.
     */
    protected function logQuote(
        FedexConfiguration $config,
        array $shipmentData,
        ?array $responseData,
        bool $success,
        ?string $errorMessage = null
    ): void {
        try {
            FedexQuoteLog::create([
                'fedex_configuration_id' =>
                    $config->id,

                'origin_postal_code' =>
                    $shipmentData['origin_postal_code'] ?? null,

                'origin_country_code' =>
                    $shipmentData['origin_country_code'] ?? null,

                'destination_postal_code' =>
                    $shipmentData['destination_postal_code'] ?? '',

                'destination_country_code' =>
                    $shipmentData['destination_country_code'] ?? 'US',

                'destination_state' =>
                    $shipmentData['destination_state'] ?? null,

                'destination_city' =>
                    $shipmentData['destination_city'] ?? null,

                'total_weight' =>
                    $shipmentData['total_weight'] ?? 0,

                'weight_unit' =>
                    $shipmentData['weight_unit'] ?? 'LB',

                'package_length' =>
                    $shipmentData['package_length'] ?? null,

                'package_width' =>
                    $shipmentData['package_width'] ?? null,

                'package_height' =>
                    $shipmentData['package_height'] ?? null,

                'dimension_unit' =>
                    $shipmentData['dimension_unit'] ?? 'IN',

                'package_value' =>
                    $shipmentData['package_value'] ?? null,

                'rate_response' =>
                    $responseData,

                'status' =>
                    $success ? 'success' : 'error',

                'error_message' =>
                    $errorMessage
                    ?? (
                        $success
                            ? null
                            : $this->extractErrorMessage(
                                $responseData ?? []
                            )
                    ),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to log FedEx quote', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Test connection to FedEx API.
     */
    public function testConnection(
        FedexConfiguration $config
    ): array {
        $token = $this->authService->getAccessToken($config);

        if ($token) {
            return [
                'success' => true,
                'message' => 'Successfully connected to FedEx API.',
            ];
        }

        return [
            'success' => false,
            'message' => 'Failed to connect. Please verify your credentials.',
        ];
    }

    /**
     * Convert a number into the string representation expected by
     * the successful FedEx request.
     *
     * 8      -> "8"
     * 8.5    -> "8.5"
     * 8.00   -> "8"
     */
    protected function formatFedexNumber($value): string
    {
        $number = (float) $value;

        if (floor($number) === $number) {
            return (string) (int) $number;
        }

        return rtrim(
            rtrim(
                number_format($number, 4, '.', ''),
                '0'
            ),
            '.'
        );
    }

    /**
     * Check whether a package dimension is positive.
     */
    protected function hasPositiveDimension($value): bool
    {
        return $value !== null
            && $value !== ''
            && is_numeric($value)
            && (float) $value > 0;
    }

    /**
     * Map legacy/old dropoff_type values to valid FedEx REST API
     * pickupType values.
     */
    protected function mapPickupType(?string $dropoffType): string
    {
        $dropoffType = strtoupper(
            trim((string) $dropoffType)
        );

        $validValues = [
            'USE_SCHEDULED_PICKUP',
            'CONTACT_FEDEX_TO_SCHEDULE',
            'DROPOFF_AT_FEDEX_LOCATION',
        ];

        if (in_array($dropoffType, $validValues, true)) {
            return $dropoffType;
        }

        /*
         * Legacy SOAP/API values.
         */
        $legacyMap = [
            'REGULAR_PICKUP'          => 'USE_SCHEDULED_PICKUP',
            'REQUEST_COURIER'         => 'CONTACT_FEDEX_TO_SCHEDULE',
            'DROP_BOX'                => 'DROPOFF_AT_FEDEX_LOCATION',
            'BUSINESS_SERVICE_CENTER' => 'DROPOFF_AT_FEDEX_LOCATION',
            'STATION'                 => 'DROPOFF_AT_FEDEX_LOCATION',
        ];

        if (isset($legacyMap[$dropoffType])) {
            return $legacyMap[$dropoffType];
        }

        return 'DROPOFF_AT_FEDEX_LOCATION';
    }
}