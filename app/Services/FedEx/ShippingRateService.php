<?php

namespace App\Services\FedEx;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\StoreShippingAddress;
use Illuminate\Support\Facades\Log;
use App\Models\Currency;
use App\Models\LocalizationSetting;
use App\Support\MeasurementUnits;
use App\Services\CurrencyConversionService;
use App\Services\CurrencyConverter;
use App\Services\Shipping\ShippingAddressRules;
use App\Services\Shipping\ShippingZoneMatcher;

class ShippingRateService
{
    protected FedExRateService $fedexRateService;

    protected CurrencyConversionService $currencyConversionService;

    protected ?ShippingZoneMatcher $zoneMatcher = null;

    /**
     * Store settings read once per quote scope (one quote, or the
     * destinations of one multi-address quote): origin address, currencies,
     * active zones and each zone's active methods. Emptied when the scope
     * ends, so a long-lived instance (a controller cached on its route, a
     * queue worker, Octane) never serves settings changed since.
     *
     * @var array<string, mixed>
     */
    private array $memo = [];

    private int $quoteDepth = 0;

    public function __construct(FedExRateService $fedexRateService, CurrencyConversionService $currencyConversionService, ?ShippingZoneMatcher $zoneMatcher = null)
    {
        $this->fedexRateService = $fedexRateService;
        $this->currencyConversionService = $currencyConversionService;
        $this->zoneMatcher = $zoneMatcher ?? new ShippingZoneMatcher();
    }

    /**
     * Get all available shipping rates for checkout
     * Combines static methods (Free, Flat Rate) + FedEx real-time rates
     *
     * Origin address ab database se aata hai (store_shipping_address table)
     * Agar database mein nahi hai to .env fallback use hoga
     *
     * $storeId: har cheez isi store ke against — zones, methods, origin address
     */
    /**
     * $onlyMethodId / $onlyServiceType: a caller that charges one selected
     * method (order-calculate, multi-address quotes) quotes only that method
     * and, for FedEx, only that service. A method's rate never depends on the
     * other methods, so the matched rate is the same as in the full list;
     * the other methods' carrier requests are simply not made.
     */
    public function getCheckoutShippingRates(
        array $destination,
        array $packageInfo,
        ?int $storeId = null,
        ?array $origin = null,
        ?string $currency = null,
        ?int $onlyMethodId = null,
        ?string $onlyServiceType = null
    ): array {
        return $this->withinQuote(fn () => $this->quoteCheckoutShippingRates(
            $destination,
            $packageInfo,
            $storeId,
            $origin,
            $currency,
            $onlyMethodId,
            $onlyServiceType
        ));
    }

    /** The body of getCheckoutShippingRates(), inside its quote scope. */
    private function quoteCheckoutShippingRates(
        array $destination,
        array $packageInfo,
        ?int $storeId = null,
        ?array $origin = null,
        ?string $currency = null,
        ?int $onlyMethodId = null,
        ?string $onlyServiceType = null
    ): array {
        $allRates = [];

        // Origin address: Database se lo (store ke against), nahi mila to .env fallback
        if (!$origin) {
            $storeAddress = $this->remember('origin|' . $storeId, fn () => StoreShippingAddress::getActive($storeId));

            if ($storeAddress) {
                $origin = $storeAddress->toOriginArray();
            } else {
                // Fallback to .env config
                $origin = [
                    'postal_code'  => config('shipping.origin_postal_code', '33139'),
                    'country_code' => config('shipping.origin_country_code', 'US'),
                    'state'        => config('shipping.origin_state', 'FL'),
                    'city'         => config('shipping.origin_city', 'Miami Beach'),
                ];
            }
        }

        // Most specific enabled zone: ZIP/Postcode → State → Country → Rest of World.
        // Only that zone's methods are used (never inherited from broader zones).
        $zone = $this->findMatchingZone(
            (string) ($destination['country_code'] ?? ''),
            $destination['state'] ?? null,
            $storeId,
            $destination['postal_code'] ?? null
        );

        if (!$zone) {
            return [
                'success' => false,
                'code'    => 'NO_SHIPPING_ZONE',
                'error'   => 'No shipping zone configured for this destination.',
                'rates'   => [],
            ];
        }

        $zoneSummary = ['id' => $zone->id, 'name' => $zone->name, 'type' => $zone->matchType()];

        $methods = $this->remember('methods|' . $storeId . '|' . $zone->id, fn () => $zone->activeShippingMethods()
            ->when($storeId, fn($q) => $q->where('store_id', $storeId))
            ->with('fedexConfiguration')
            ->get());
        if ($onlyMethodId !== null) {
            $methods = $methods->filter(fn ($method) => (int) $method->id === $onlyMethodId)->values();
        }

        // A zone without active methods blocks shipping to its area.
        if ($methods->isEmpty()) {
            return [
                'success' => false,
                'code'    => 'SHIPPING_NOT_AVAILABLE',
                'error'   => 'Shipping is not available to this destination.',
                'zone'    => $zoneSummary,
                'rates'   => [],
            ];
        }

        // Product rules (free shipping / fixed shipping cost) and the
        // subtotals every method evaluates its conditions on.
        $rules = $this->packageRules($packageInfo);
        // Shipping amounts are configured in the store default currency,
        // like product prices, and converted with the store's own rates.
        $storeCurrencies = $this->storeCurrencies($storeId);
        $baseCurrency = $this->baseCurrencyCode($storeCurrencies);
        // The order's selected currency (every checkout and order path
        // passes it); without one, the store default currency, never an
        // assumed USD.
        $targetCurrency = strtoupper(trim((string) $currency)) ?: $baseCurrency;
        // Precision of configured amounts (store default currency) and of
        // the quoted currency: each currency's own decimal_places.
        $baseDecimals = $this->decimalsFor($baseCurrency, $storeCurrencies);
        $targetDecimals = $this->decimalsFor($targetCurrency, $storeCurrencies);
        $zone->baseDecimals = $baseDecimals;
        foreach ($methods as $method) {
            $method->baseDecimals = $baseDecimals;
        }
        // Estimated Freight Cost weight ranges are in the store's
        // localization weight unit, like product weights. A package that
        // names another unit (a dashboard package total) is converted to it
        // for range matching only; the carrier request keeps the package's
        // own weight and unit.
        $rules['range_weight'] = $this->rangeWeight($rules['weight'], $packageInfo['weight_unit'] ?? null, $storeId);
        $rules['fixed_charge'] = round($rules['fixed_charge'], $baseDecimals);
        $rules['fixed_value'] = round($rules['fixed_value'], $baseDecimals);
        $rules['carrier_value'] = round($rules['carrier_value'], $baseDecimals);
        $subtotal = (float) ($packageInfo['order_total'] ?? 0);
        $discountedSubtotal = (float) ($packageInfo['discounted_order_total'] ?? $subtotal);
        $separateHandling = $zone->getAttribute('handling_fee_type') !== 'none'
            && $zone->showsHandlingFeeSeparately();
        $conversionFailed = fn () => [
            'success' => false,
            'code' => 'SHIPPING_CURRENCY_CONVERSION_FAILED',
            'error' => 'Shipping rates could not be converted to the selected currency.',
            'zone' => $zoneSummary,
            'origin' => $origin,
            'rates' => [],
        ];

        // Every product ships free or at its own fixed cost: those charges
        // apply regardless of the zone's other settings and no method
        // calculates anything. One option carries them (see productRuleRate);
        // Pickup in Store and Ship on my own stay separate delivery choices.
        $productRulesOnly = $this->hasItemDetails($packageInfo) && !$rules['has_chargeable'];
        $productRuleMethod = $productRulesOnly
            ? $this->productRuleMethod($methods, $subtotal, $discountedSubtotal)
            : null;
        $productRuleRateAdded = false;

        foreach ($methods as $method) {
            if ($productRulesOnly && !$this->isDeliveryAlternative($method)) {
                if ($productRuleRateAdded || $productRuleMethod === null || $method->id !== $productRuleMethod->id) {
                    continue;
                }
                try {
                    $productRate = $this->productRuleRate($zone, $method, $rules['fixed_charge'], $targetCurrency, $baseCurrency, $storeCurrencies, $separateHandling, $targetDecimals);
                } catch (\Throwable $e) {
                    Log::error('Fixed product shipping currency conversion failed', [
                        'method_id' => $method->id,
                        'currency' => $targetCurrency,
                        'error' => $e->getMessage(),
                    ]);
                    return $conversionFailed();
                }
                $allRates[] = $productRate;
                $productRuleRateAdded = true;
                continue;
            }

            // Inputs only: the subtotal decides eligibility and ranges; it is
            // never part of the charge.
            $conditionSubtotal = $method->conditionSubtotal($subtotal, $discountedSubtotal);

            // Static methods, and carrier methods when no product needs a
            // carrier shipment (every product ships free or at its fixed cost).
            if (!$method->isFedexRealtime() || !$rules['has_chargeable']) {
                if ($method->isFedexRealtime()) {
                    $fedexConfig = $method->fedexConfiguration;
                    if (!$fedexConfig || !$fedexConfig->is_connected) {
                        continue;
                    }
                    $methodCharge = 0.0;
                } else {
                    $methodCharge = $this->staticMethodCharge($method, $conditionSubtotal, $rules);
                }

                if ($methodCharge !== null) {
                    // Charge = method charge + the fixed product charges this
                    // method applies + the zone handling fee. Ship on my own
                    // and Pickup in Store charge nothing at all.
                    $fixedCharge = $method->chargesFixedProductShipping() ? $rules['fixed_charge'] : 0.0;
                    $shippingBase = round($methodCharge + $fixedCharge, $baseDecimals);
                    $feeBase = $method->isNoChargeMethod() ? 0.0 : $this->handlingFee($zone, $method, $methodCharge);
                    $totalBase = round($shippingBase + $feeBase, $baseDecimals);

                    try {
                        $convertedRate = $this->convertAmount(
                            (float) $totalBase,
                            $baseCurrency,
                            $targetCurrency,
                            $storeCurrencies
                        );
                    } catch (\Throwable $e) {
                        Log::error(
                            'Static shipping currency conversion failed',
                            [
                                'method_id' => $method->id,
                                'currency' => $targetCurrency,
                                'error' => $e->getMessage(),
                            ]
                        );
                        // A configured static method cannot be quoted safely
                        // when currency conversion fails. Do not return a
                        // partial list that could make checkout use a stale or
                        // client-supplied amount for this method.
                        return $conversionFailed();
                    }

                    // Split the converted total in the same proportions, so
                    // the parts always add up to the charged total.
                    $fee = $totalBase > 0 ? round($convertedRate * $feeBase / $totalBase, $targetDecimals) : 0.0;
                    $fixed = $totalBase > 0 ? round($convertedRate * $fixedCharge / $totalBase, $targetDecimals) : 0.0;

                    $allRates[] = $this->withCharges([
                        'method_id'     => $method->id,
                        ...$this->rateIdentity($method, $fixedCharge),
                        'currency'      => $targetCurrency,
                        'transit_days'  => null,
                        'delivery_date' => null,
                        'service_type'  => $method->method_type,
                        'is_fedex'      => $method->isFedexRealtime(),
                    ], (float) $convertedRate, $fixed, $fee, $separateHandling, $targetDecimals);
                }
                continue;
            }

            // FedEx Real-time Rates
            $fedexConfig = $method->fedexConfiguration;
            if (!$fedexConfig || !$fedexConfig->is_connected) {
                Log::warning('FedEx method not connected', ['method_id' => $method->id]);
                continue;
            }

            // FedEx currency: the order currency (as before), unless this
            // FedEx account and origin are known to accept only other
            // currencies (learned from FedEx's own CURRENCY.TYPE.INVALID
            // answer, see fedexRetryCurrency). FedEx's rates are then in that
            // currency and converted once to the order currency below.
            // The address FedEx is quoted for, as BigCommerce sends it: a US
            // territory (Puerto Rico, Guam, ...) as its own country; no FedEx
            // rate for a US military address (APO/FPO). The zone stays the
            // one matched for the US address above.
            $carrierAddress = ShippingAddressRules::carrierAddress($destination['country_code'] ?? null, $destination['state'] ?? null);
            if ($carrierAddress === null) {
                Log::info('FedEx rates skipped: no FedEx service to US military addresses', [
                    'method_id' => $method->id,
                    'destination_state' => $destination['state'] ?? null,
                ]);
                continue;
            }

            $fedexAccountKey = $this->fedexAccountCurrencyKey($fedexConfig, (string) ($origin['country_code'] ?? ''));
            $accountCurrency = $this->learnedFedexCurrency($fedexAccountKey, $storeCurrencies);
            $quoteCurrency = $accountCurrency ?? $currency;
            $valueCurrency = $accountCurrency ?? $targetCurrency;
            $fedexResult = null;
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                // Package value and customs values of the FedEx-shipped
                // products, converted once from the store default currency to
                // the currency FedEx is quoted in.
                try {
                    $carrierValues = $this->carrierValues($packageInfo, $valueCurrency, $baseCurrency, $storeCurrencies);
                } catch (\Throwable $e) {
                    Log::error('FedEx package value currency conversion failed', [
                        'method_id' => $method->id,
                        'currency' => $valueCurrency,
                        'message' => $e->getMessage(),
                    ]);
                    continue 2;
                }
                $storeUnits = $this->storeUnits($storeId);
                $packageBox = isset($packageInfo['package_length']) || isset($packageInfo['package_width']) || isset($packageInfo['package_height'])
                    ? [
                        'length' => $packageInfo['package_length'] ?? null,
                        'width'  => $packageInfo['package_width'] ?? null,
                        'height' => $packageInfo['package_height'] ?? null,
                    ]
                    : $this->packageDimensions($carrierValues['items'], $storeUnits['factoring']);

                $shipmentData = [
                    'origin_postal_code'       => $origin['postal_code'],
                    'origin_country_code'      => $origin['country_code'],
                    'origin_state'             => $origin['state'] ?? null,
                    'origin_city'              => $origin['city'] ?? null,
                    'destination_postal_code'  => $destination['postal_code'] ?? null,
                    'destination_country_code' => $carrierAddress['countryCode'],
                    'destination_state'        => $carrierAddress['stateCode'],
                    'destination_city'         => $destination['city'] ?? null,
                    // Only products the carrier ships (not free / fixed-cost ones).
                    'total_weight'             => $rules['weight'] > 0 ? $rules['weight'] : ($packageInfo['total_weight'] ?? 1.0),
                    // The package's unit: the store's configured weight unit;
                    // FedExRateService converts it to LB or KG.
                    'weight_unit'              => $packageInfo['weight_unit'] ?? $storeUnits['weight'],
                    // The package's own dimensions (dashboard), else the box of
                    // the FedEx-shipped cart products, in the store's length unit.
                    'package_length'           => $packageBox['length'],
                    'package_width'            => $packageBox['width'],
                    'package_height'           => $packageBox['height'],
                    'dimension_unit'           => $packageInfo['dimension_unit'] ?? $storeUnits['length'],
                    // The store's default country (localization), used for a
                    // product without its own country of origin.
                    'default_country_of_origin' => $storeUnits['country'],
                    // Declared value of the carrier-shipped products only, in
                    // the order currency.
                    'package_value'            => $carrierValues['package_value'],
                    // Currency of package_value and of the customs values.
                    'value_currency'           => $carrierValues['currency'],
                    // Products the carrier ships, for international customs,
                    // with unit prices and line totals in that currency.
                    'customs_items'            => $carrierValues['items'],
                ];



                $fedexResult = $this->fedexRateService->getRates(
                    $fedexConfig,
                    $shipmentData,
                    $quoteCurrency,
                    $onlyMethodId !== null && $onlyServiceType !== null && trim($onlyServiceType) !== '' ? [$onlyServiceType] : null
                );

                if ($fedexResult['success'] || $attempt === 2) {
                    break;
                }
                // Only a currency rejection is retried, once, in a currency
                // FedEx named and the store can convert (never guessed).
                $retryCurrency = $this->fedexRetryCurrency($fedexResult, $quoteCurrency, $valueCurrency, $storeCurrencies, $fedexConfig, $method);
                if ($retryCurrency === null) {
                    break;
                }
                $this->rememberFedexCurrency($fedexAccountKey, $retryCurrency);
                $quoteCurrency = $valueCurrency = $retryCurrency;
            }

            if ($fedexResult['success']) {
                // Fixed product charges are configured in the store base
                // currency. Percentage handling fees use each carrier service
                // charge in its response currency.
                try {
                    $fixed = $this->convertExtra($rules['fixed_charge'], $targetCurrency, $baseCurrency, $storeCurrencies);
                } catch (\Throwable $e) {
                    Log::error('Shipping extras currency conversion failed', [
                        'method_id' => $method->id,
                        'currency' => $targetCurrency,
                        'error' => $e->getMessage(),
                    ]);
                    return $conversionFailed();
                }

                foreach ($fedexResult['rates'] as $rate) {
                    $carrierCharge = (float) ($rate['total_charge'] ?? 0);
                    // FedEx falls back to another currency (usually the
                    // account's) when it cannot quote in the requested one:
                    // convert it instead of charging it as the target amount.
                    $rateCurrency = strtoupper((string) ($rate['currency'] ?? $targetCurrency));
                    if ($rateCurrency !== '' && $rateCurrency !== $targetCurrency) {
                        try {
                            $carrierCharge = $this->convertAmount($carrierCharge, $rateCurrency, $targetCurrency, $storeCurrencies);
                        } catch (\Throwable $e) {
                            Log::error('FedEx rate currency conversion failed', [
                                'method_id' => $method->id,
                                'from' => $rateCurrency,
                                'currency' => $targetCurrency,
                                'error' => $e->getMessage(),
                            ]);
                            return $conversionFailed();
                        }
                        $rate['currency'] = $targetCurrency;
                    }
                    try {
                        $fee = $this->fedexHandlingFee($zone, $method, $carrierCharge, $targetCurrency, $baseCurrency, $storeCurrencies);
                    } catch (\Throwable $e) {
                        Log::error('FedEx handling fee currency conversion failed', [
                            'method_id' => $method->id,
                            'currency' => $targetCurrency,
                            'error' => $e->getMessage(),
                        ]);
                        return $conversionFailed();
                    }

                    $allRates[] = $this->withCharges(array_merge($rate, [
                        'method_id'   => $method->id,
                        'method_type' => 'fedex_realtime',
                        'is_fedex'    => true,
                    ]), round($carrierCharge + $fixed + $fee, $targetDecimals), $fixed, $fee, $separateHandling, $targetDecimals);
                }
            } else {
                Log::warning('FedEx rate fetch failed', ['method_id' => $method->id, 'error' => $fedexResult['error']]);
            }
        }

        usort($allRates, function ($a, $b) {
            if (!$a['is_fedex'] && $b['is_fedex']) return -1;
            if ($a['is_fedex'] && !$b['is_fedex']) return 1;
            return $a['total_charge'] <=> $b['total_charge'];
        });

        if (empty($allRates) && $onlyMethodId !== null) {
            // Only the selected method was quoted and it has no rate: the
            // caller reports that method as unavailable.
            return [
                'success' => true,
                'zone'    => $zoneSummary,
                'origin'  => $origin,
                'rates'   => [],
            ];
        }

        if (empty($allRates)) {
            return [
                'success' => false,
                'code'    => 'NO_ELIGIBLE_RATES',
                'error'   => 'No shipping method is available for this destination and order.',
                'zone'    => $zoneSummary,
                'origin'  => $origin,
                'rates'   => [],
            ];
        }

        return [
            'success' => true,
            'zone'    => $zoneSummary,
            'origin'  => $origin,
            'rates'   => $allRates,
        ];
    }

    protected function findMatchingZone(string $countryCode, ?string $stateCode = null, ?int $storeId = null, ?string $postalCode = null): ?ShippingZone
    {
        return $this->zoneMatcher->match($storeId, $countryCode, $stateCode, $postalCode);
    }

    /**
     * Product shipping rules of the package:
     *  - free_shipping products ship free: no weight, count or charge for
     *    any method (their value still counts in the order subtotal);
     *  - products with a fixed_shipping_cost are charged that cost x
     *    quantity on every method, and the method itself does not charge
     *    for them (no weight or count);
     *  - every other product is charged by the method.
     * Without item details (a dashboard-supplied package), the aggregate
     * values are used as before.
     *
     * Precedence per product: free_shipping, then fixed_shipping_cost > 0,
     * then the method. carrier_value is the value of the method-charged
     * products (a carrier's declared value).
     *
     * @return array{weight: float, count: int, fixed_charge: float, fixed_value: float, carrier_value: float, has_chargeable: bool}
     */
    protected function packageRules(array $packageInfo): array
    {
        if (!$this->hasItemDetails($packageInfo)) {
            return [
                'weight'         => (float) ($packageInfo['total_weight'] ?? 0),
                'count'          => (int) ($packageInfo['item_count'] ?? 1),
                'fixed_charge'   => 0.0,
                'fixed_value'    => 0.0,
                'carrier_value'  => (float) ($packageInfo['package_value'] ?? $packageInfo['order_total'] ?? 0),
                'has_chargeable' => true,
            ];
        }

        $items = $packageInfo['items'];
        $rules = ['weight' => 0.0, 'count' => 0, 'fixed_charge' => 0.0, 'fixed_value' => 0.0, 'carrier_value' => 0.0, 'has_chargeable' => false];
        foreach ($items as $item) {
            $quantity = max(0, (int) ($item['quantity'] ?? 0));
            if ($quantity === 0 || !empty($item['free_shipping'])) {
                continue;
            }
            $fixed = (float) ($item['fixed_shipping_cost'] ?? 0);
            if ($fixed > 0) {
                $rules['fixed_charge'] += $fixed * $quantity;
                $rules['fixed_value'] += (float) ($item['line_total'] ?? 0);
                continue;
            }
            $rules['weight'] += (float) ($item['weight'] ?? 0);
            $rules['count'] += $quantity;
            $rules['carrier_value'] += (float) ($item['line_total'] ?? 0);
            $rules['has_chargeable'] = true;
        }
        // Weight only; money parts are rounded to the store default
        // currency's precision by the caller.
        $rules['weight'] = round($rules['weight'], 2);

        return $rules;
    }

    /**
     * The static method's own charge (base currency), or null when the
     * method is not offered for this package.
     */
    protected function staticMethodCharge(ShippingMethod $method, float $conditionSubtotal, array $rules): ?float
    {
        if (!$rules['has_chargeable']) {
            // Nothing for the method to charge for; its availability
            // conditions (free-shipping minimum) still apply.
            if (!in_array($method->method_type, ['free_shipping', 'flat_rate', 'flat_rate_weight', 'custom_label', 'pickup_in_store'], true)) {
                return null;
            }
            if ($method->method_type === 'free_shipping'
                && $method->calculateStaticRate($conditionSubtotal, 0.0, 0) === null) {
                return null;
            }

            return 0.0;
        }

        $charge = $method->calculateStaticRate($conditionSubtotal, $rules['range_weight'] ?? $rules['weight'], max(1, $rules['count']));

        return $charge === null ? null : max(0.0, (float) $charge);
    }

    /**
     * The method-charged weight in the store's localization weight unit
     * (physical_dimensions.weight_unit), at 2 decimals as package weights
     * are compared. Package weights without a unit, or in an unknown one,
     * are already in the store unit (ShippingPackageBuilder).
     */
    protected function rangeWeight(float $weight, ?string $packageUnit, ?int $storeId): float
    {
        if ($packageUnit === null || trim($packageUnit) === '') {
            return round($weight, 2);
        }
        $converted = MeasurementUnits::convertWeight($weight, $packageUnit, $this->storeUnits($storeId)['weight']);

        return round($converted ?? $weight, 2);
    }

    /**
     * The package's products that the carrier ships: the same products
     * packageRules() weighs and values (not free_shipping, no fixed cost).
     * Empty without item details.
     *
     * @return array<int, array>
     */
    protected function carrierItems(array $packageInfo): array
    {
        if (!$this->hasItemDetails($packageInfo)) {
            return [];
        }

        return array_values(array_filter($packageInfo['items'], static function ($item) {
            return (int) ($item['quantity'] ?? 0) > 0
                // Dashboard custom products have no weight or customs data.
                && empty($item['is_custom'])
                && empty($item['free_shipping'])
                && (float) ($item['fixed_shipping_cost'] ?? 0) <= 0;
        }));
    }

    /**
     * FedEx-shipped products' value in the order currency, converted once
     * from the store default currency (product prices) with the store's
     * own exchange rates:
     *  - items: carrierItems() with unit_price and line_total converted;
     *  - package_value: their line totals' sum (declared value), or the
     *    package's own value when it lists no products;
     *  - currency: the order currency, or the store default currency when
     *    FedEx does not support the order currency (logged).
     *
     * @return array{currency: string, package_value: float|null, items: array<int, array>}
     */
    protected function carrierValues(array $packageInfo, string $targetCurrency, string $baseCurrency, array $storeCurrencies): array
    {
        $currency = $targetCurrency;
        if (!FedExRateService::supportsCurrency($currency) && $currency !== $baseCurrency) {
            Log::warning('FedEx does not support the order currency; package values use the store default currency', [
                'currency' => $currency,
                'base_currency' => $baseCurrency,
            ]);
            $currency = $baseCurrency;
        }

        $items = [];
        foreach ($this->carrierItems($packageInfo) as $item) {
            $item['unit_price'] = $this->convertAmount((float) ($item['unit_price'] ?? 0), $baseCurrency, $currency, $storeCurrencies);
            $item['line_total'] = $this->convertAmount((float) ($item['line_total'] ?? 0), $baseCurrency, $currency, $storeCurrencies);
            $items[] = $item;
        }

        if ($this->hasItemDetails($packageInfo)) {
            $value = round(array_sum(array_column($items, 'line_total')), $this->decimalsFor($currency, $storeCurrencies));
        } else {
            $raw = $packageInfo['package_value'] ?? $packageInfo['order_total'] ?? null;
            $value = $raw === null ? null : $this->convertAmount((float) $raw, $baseCurrency, $currency, $storeCurrencies);
        }

        return ['currency' => $currency, 'package_value' => $value, 'items' => $items];
    }

    /**
     * The store's localization settings that shipping uses:
     *  - weight / length: package labels of physical_dimensions.weight_unit
     *    and length_unit, for packages that do not name their own;
     *  - factoring: physical_dimensions.factoring_dimension;
     *  - country: country.country_code (2 letters), or null.
     *
     * @return array{weight: string, length: string, factoring: string, country: string|null}
     */
    protected function storeUnits(?int $storeId): array
    {
        return $this->remember('units|' . $storeId, function () use ($storeId) {
            $defaults = LocalizationSetting::fallbackSettings();
            // The request's cached store settings (StoreLocalization), as the
            // package builder reads them: one lookup per request.
            $settings = app(\App\Services\StoreLocalization::class)->settings($storeId);
            $dimensions = $settings['physical_dimensions'];
            $country = strtoupper(trim((string) ($settings['country']['country_code'] ?? '')));

            return [
                'weight' => MeasurementUnits::weightLabel($dimensions['weight_unit'] ?? null)
                    ?? MeasurementUnits::weightLabel($defaults['physical_dimensions']['weight_unit']),
                'length' => MeasurementUnits::lengthLabel($dimensions['length_unit'] ?? null)
                    ?? MeasurementUnits::lengthLabel($defaults['physical_dimensions']['length_unit']),
                'factoring' => (string) ($dimensions['factoring_dimension'] ?? $defaults['physical_dimensions']['factoring_dimension']),
                'country' => preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
            ];
        });
    }

    /**
     * The box of the FedEx-shipped cart products, from each product's
     * dimensions JSON and quantity, in the store's length unit: the store's
     * factoring dimension (localization factoring_dimension, e.g.
     * product_depth) is stacked (unit value x quantity, summed); the other
     * two are the largest product's. FedEx length is the depth.
     *
     * When any of these products has a missing or zero dimension, no
     * dimensions are returned (FedEx rates without them) rather than
     * inventing a measurement.
     *
     * @return array{length: float|null, width: float|null, height: float|null}
     */
    protected function packageDimensions(array $items, string $factoring): array
    {
        $none = ['length' => null, 'width' => null, 'height' => null];
        if ($items === []) {
            return $none;
        }

        $stacked = match ($factoring) {
            'product_width' => 'width',
            'product_height' => 'height',
            default => 'depth',
        };
        $box = ['width' => 0.0, 'height' => 0.0, 'depth' => 0.0];

        foreach ($items as $item) {
            $quantity = max(0, (int) ($item['quantity'] ?? 0));
            foreach (['width', 'height', 'depth'] as $side) {
                $value = $item[$side] ?? null;
                if (!is_numeric($value) || (float) $value <= 0) {
                    return $none;
                }
                $box[$side] = $side === $stacked
                    ? $box[$side] + (float) $value * $quantity
                    : max($box[$side], (float) $value);
            }
        }

        return [
            'length' => round($box['depth'], 4),
            'width'  => round($box['width'], 4),
            'height' => round($box['height'], 4),
        ];
    }

    /** Whether the package lists its products (built by ShippingPackageBuilder). */
    protected function hasItemDetails(array $packageInfo): bool
    {
        $items = $packageInfo['items'] ?? null;

        return is_array($items) && $items !== [];
    }

    /** Pickup in Store and Ship on my own: delivery choices, not shipping quotes. */
    protected function isDeliveryAlternative(ShippingMethod $method): bool
    {
        return in_array($method->method_type, ['pickup_in_store', 'custom_label'], true);
    }

    /**
     * The method that carries the one option of a cart whose products all
     * ship free or at their own fixed cost: the zone's first Free Shipping
     * method whose minimum the order meets (an order-level free-shipping
     * benefit applies), else the zone's first offering method. Pickup in
     * Store and Ship on my own are never chosen; a FedEx method must be
     * connected. Null when the zone has no such method.
     */
    protected function productRuleMethod(iterable $methods, float $subtotal, float $discountedSubtotal): ?ShippingMethod
    {
        $first = null;
        foreach ($methods as $method) {
            if ($this->isDeliveryAlternative($method)
                || ($method->isFedexRealtime() && !($method->fedexConfiguration?->is_connected))) {
                continue;
            }
            if ($method->method_type === 'free_shipping') {
                $conditionSubtotal = $method->conditionSubtotal($subtotal, $discountedSubtotal);
                if ($method->calculateStaticRate($conditionSubtotal, 0.0, 0) !== null) {
                    return $method;
                }
                continue;
            }
            $first ??= $method;
        }

        return $first;
    }

    /**
     * The one option of a cart whose products all ship free or at their own
     * fixed cost. No method charge or carrier request:
     *  - the products' fixed cost decides the charge (the sum of fixed cost x
     *    quantity; a qualifying Free Shipping method that excludes fixed-cost
     *    products does not waive it): "Fixed shipping", method_type
     *    fixed_shipping;
     *  - a qualifying Free Shipping method that waives it: its own name, 0;
     *  - every product ships free: "Free Shipping", 0.
     * Every rate, free or not, carries the zone handling fee once
     * (productRuleHandlingFee(): fixed amounts apply, percentages of the
     * method charge are 0 since there is no method charge and fixed product
     * shipping is never a percentage base). The rate keeps the carrying
     * method's method_id and service_type, so a checkout that quotes only
     * that method (and service) gets this same rate.
     */
    protected function productRuleRate(ShippingZone $zone, ShippingMethod $method, float $fixedChargeBase, string $targetCurrency, string $baseCurrency, array $storeCurrencies, bool $separateHandling, int $targetDecimals): array
    {
        if ($method->method_type === 'free_shipping' && !$method->chargesFixedProductShipping()) {
            $fixedChargeBase = 0.0;
        }
        $feeBase = $this->productRuleHandlingFee($zone, $method);

        $fixed = $this->convertExtra($fixedChargeBase, $targetCurrency, $baseCurrency, $storeCurrencies);
        $fee = $this->convertExtra($feeBase, $targetCurrency, $baseCurrency, $storeCurrencies);

        return $this->withCharges([
            'method_id'     => $method->id,
            ...$this->rateIdentity($method, $fixedChargeBase, true),
            'currency'      => $targetCurrency,
            'transit_days'  => null,
            'delivery_date' => null,
            'service_type'  => $method->method_type,
            'is_fedex'      => false,
        ], round($fixed + $fee, $targetDecimals), $fixed, $fee, $separateHandling, $targetDecimals);
    }

    /**
     * method_type and display_name of a static rate. A rate whose only
     * charge is the products' fixed shipping cost is "Fixed shipping"
     * (method_type fixed_shipping), never labelled free:
     *  - a Free Shipping method that charges fixed product shipping
     *    (exclude_fixed_shipping_products), in any cart;
     *  - the one option of a cart whose products all ship free or at their
     *    fixed cost ($productRulesOnly), whatever method carries it.
     * Otherwise a Free Shipping method keeps its own name; the free option of
     * an all-free-products cart carried by another method is "Free Shipping";
     * every other method keeps its own type and name. method_id and
     * service_type are never changed here: rate matching uses those.
     *
     * @return array{method_type: string, display_name: string}
     */
    protected function rateIdentity(ShippingMethod $method, float $fixedCharge, bool $productRulesOnly = false): array
    {
        $isFreeMethod = $method->method_type === 'free_shipping';
        if ($fixedCharge > 0 && ($isFreeMethod || $productRulesOnly)) {
            return ['method_type' => 'fixed_shipping', 'display_name' => 'Fixed shipping'];
        }
        if ($productRulesOnly && !$isFreeMethod) {
            return ['method_type' => $method->method_type, 'display_name' => 'Free Shipping'];
        }

        return ['method_type' => $method->method_type, 'display_name' => $method->display_name];
    }

    /**
     * Handling fee (store default currency) of the one option of a cart
     * whose products all ship free or at their fixed cost, free or not: the
     * zone's single fee, or in per-method mode the carrying method's own fee.
     * No method charge is a base.
     */
    protected function productRuleHandlingFee(ShippingZone $zone, ShippingMethod $method): float
    {
        $type = (string) $zone->getAttribute('handling_fee_type');
        if ($type === 'none') {
            return 0.0;
        }
        if ($type === 'single') {
            return $zone->handlingFee(0.0);
        }

        return $method->handlingFee(0.0, $type);
    }

    /** The active UI mode selects one shared zone fee or independent method fees. */
    protected function handlingFee(ShippingZone $zone, ShippingMethod $method, float $methodShippingCharge): float
    {
        // The zone controls whether any method in it may charge a handling
        // fee. Method-level settings apply only when the zone uses per-method
        // handling (or when legacy zone values fall through to that behavior).
        if ($zone->getAttribute('handling_fee_type') === 'none') {
            return 0.0;
        }

        // Ship on my own has no charge or fee. Free Shipping rates carry the
        // fee like every other rate (single: the zone fee; per method: the
        // method's own fee).
        if ($method->isNoChargeMethod()) {
            return 0.0;
        }

        if ($method->method_type === 'pickup_in_store') {
            return $method->handlingFee($methodShippingCharge, (string) $zone->getAttribute('handling_fee_type'));
        }

        if ($zone->getAttribute('handling_fee_type') === 'single') {
            return $zone->handlingFee($methodShippingCharge);
        }

        return $method->handlingFee($methodShippingCharge, (string) $zone->getAttribute('handling_fee_type'));
    }

    /** FedEx carrier amounts are already in target currency; fixed extras are converted separately. */
    protected function fedexHandlingFee(ShippingZone $zone, ShippingMethod $method, float $carrierCharge, string $targetCurrency, string $baseCurrency, array $storeCurrencies): float
    {
        if ($zone->getAttribute('handling_fee_type') === 'none') {
            return 0.0;
        }

        if (in_array($method->method_type, ['free_shipping', 'custom_label', 'pickup_in_store'], true)) {
            return 0.0;
        }

        if ($zone->getAttribute('handling_fee_type') === 'single') {
            $amount = $zone->getAttribute('handling_fee_amount');
            $type = $zone->getAttribute('handling_fee_amount_type');
        } else {
            $amount = $method->getAttribute('handling_fee_amount');
            $type = $method->getAttribute('handling_fee_amount_type');
        }

        if (!is_numeric($amount) || (float) $amount <= 0) {
            return 0.0;
        }

        return $type === 'percentage'
            ? round(max(0.0, $carrierCharge) * (float) $amount / 100, $this->decimalsFor($targetCurrency, $storeCurrencies))
            : $this->convertExtra((float) $amount, $targetCurrency, $baseCurrency, $storeCurrencies);
    }

    /** Base-currency amount in the target currency (no call for zero). */
    /**
     * Cache key of the currency a FedEx account accepts for shipments from
     * one origin country: per tenant database, FedEx credentials and account
     * (a saved configuration change starts a new key).
     */
    private function fedexAccountCurrencyKey(\App\Models\FedexConfiguration $config, string $originCountry): string
    {
        try {
            $tenantDatabase = (string) \Illuminate\Support\Facades\DB::connection('tenant')->getDatabaseName();
        } catch (\Throwable) {
            $tenantDatabase = '';
        }

        return 'fedex_account_currency_' . hash('sha256', json_encode([
            $tenantDatabase,
            $config->getKey(),
            (string) $config->updated_at,
            (string) $config->api_base_url,
            (string) $config->client_id,
            (string) $config->account_number,
            strtoupper(trim($originCountry)),
        ]));
    }

    /** The learned account currency, when the store can still convert it (else null). */
    private function learnedFedexCurrency(string $key, array $storeCurrencies): ?string
    {
        try {
            $code = \Illuminate\Support\Facades\Cache::get($key);
        } catch (\Throwable) {
            return null;
        }

        return is_string($code) && isset($storeCurrencies[$code]) ? $code : null;
    }

    private function rememberFedexCurrency(string $key, string $code): void
    {
        try {
            \Illuminate\Support\Facades\Cache::put($key, $code, now()->addSeconds(max(60, (int) config('services.fedex.account_currency_ttl', 86400))));
        } catch (\Throwable) {
            // Learned again on the next quote.
        }
    }

    /**
     * After FedEx rejected the currency (CURRENCY.TYPE.INVALID, with the
     * currencies valid for this account and shipment): the first of those
     * the store has an exchange rate for. Null when the error was not about
     * the currency, the rejected currency was already one of them, or the
     * store cannot convert any of them (logged with the action to take).
     */
    private function fedexRetryCurrency(array $fedexResult, ?string $quoteCurrency, string $valueCurrency, array $storeCurrencies, \App\Models\FedexConfiguration $config, ShippingMethod $method): ?string
    {
        $allowed = array_map('strtoupper', (array) ($fedexResult['allowedCurrencies'] ?? []));
        if ($allowed === []) {
            return null;
        }
        $sent = array_filter([strtoupper((string) $quoteCurrency), strtoupper($valueCurrency)]);
        if (array_diff($sent, $allowed) === []) {
            return null;
        }

        foreach ($allowed as $code) {
            if (isset($storeCurrencies[$code])) {
                Log::info('FedEx account currency differs from the order currency; quoting in the account currency', [
                    'method_id' => $method->id,
                    'fedex_configuration_id' => $config->id,
                    'order_currency' => $quoteCurrency ?? $valueCurrency,
                    'fedex_currency' => $code,
                    'allowed_currencies' => $allowed,
                ]);

                return $code;
            }
        }

        Log::error('FedEx rates unavailable: the FedEx account does not accept the order currency and the store cannot convert any currency it accepts', [
            'method_id' => $method->id,
            'fedex_configuration_id' => $config->id,
            'order_currency' => $quoteCurrency ?? $valueCurrency,
            'allowed_currencies' => $allowed,
            'action' => 'Add one of the allowed currencies (' . implode(', ', $allowed) . ') to the store currencies with an exchange rate, so FedEx rates can be converted to the order currency.',
        ]);

        return null;
    }

    protected function convertExtra(float $amount, string $targetCurrency, string $baseCurrency = 'USD', array $storeCurrencies = []): float
    {
        if ($amount <= 0) {
            return 0.0;
        }

        return $this->convertAmount($amount, $baseCurrency, $targetCurrency, $storeCurrencies);
    }

    /**
     * Converts with the store's configured exchange rates when both
     * currencies are set up for the store (the rates checkout charges
     * products with). Otherwise falls back to the market rate service, as
     * before. Rounded to the target currency's decimals (the provider's
     * minor unit for a currency the store has not configured).
     *
     * @param array<string, Currency> $storeCurrencies keyed by upper-case code
     */
    protected function convertAmount(float $amount, string $fromCurrency, string $toCurrency, array $storeCurrencies): float
    {
        $fromCurrency = strtoupper($fromCurrency);
        $toCurrency = strtoupper($toCurrency);
        $target = $storeCurrencies[$toCurrency] ?? null;

        if ($fromCurrency === $toCurrency) {
            return $target
                ? (float) app(CurrencyConverter::class)->round($amount, $target)
                : round($amount, CurrencyConverter::providerExponent($toCurrency));
        }

        $source = $storeCurrencies[$fromCurrency] ?? null;
        if ($source && $target) {
            return (float) app(CurrencyConverter::class)->between($amount, $source, $target);
        }

        return round((float) $this->currencyConversionService->convert($amount, $fromCurrency, $toCurrency), $this->decimalsFor($toCurrency, $storeCurrencies));
    }

    /**
     * Decimal places of a currency for this store: its configured
     * decimal_places, else the provider's minor unit for the code.
     *
     * @param array<string, Currency> $storeCurrencies keyed by upper-case code
     */
    protected function decimalsFor(string $code, array $storeCurrencies): int
    {
        $currency = $storeCurrencies[strtoupper($code)] ?? null;

        return $currency
            ? app(CurrencyConverter::class)->decimals($currency)
            : CurrencyConverter::providerExponent($code);
    }

    /** @return array<string, Currency> the store's currencies keyed by upper-case code */
    /**
     * Runs $work as one quote scope: store settings are read once inside it
     * and forgotten when the outermost scope ends (also on exceptions).
     */
    public function withinQuote(callable $work): mixed
    {
        if ($this->quoteDepth++ === 0) {
            $this->zoneMatcher?->rememberZones(true);
        }
        try {
            return $work();
        } finally {
            if (--$this->quoteDepth === 0) {
                $this->memo = [];
                $this->zoneMatcher?->rememberZones(false);
            }
        }
    }

    /** A value computed once per quote scope (every time outside one). */
    private function remember(string $key, callable $resolve): mixed
    {
        if ($this->quoteDepth === 0) {
            return $resolve();
        }
        if (!array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $resolve();
        }

        return $this->memo[$key];
    }

    protected function storeCurrencies(?int $storeId): array
    {
        if (!$storeId) {
            return [];
        }
        try {
            return $this->remember('currencies|' . $storeId, fn () => Currency::query()
                ->where('store_id', $storeId)
                ->get()
                ->keyBy(fn (Currency $currency) => strtoupper((string) $currency->code))
                ->all());
        } catch (\Throwable $e) {
            Log::warning('Store currencies unavailable for shipping conversion', ['store_id' => $storeId, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /** The store default currency's code: the currency shipping amounts are configured in. */
    protected function baseCurrencyCode(array $storeCurrencies): string
    {
        foreach ($storeCurrencies as $code => $currency) {
            if ($currency->is_default) {
                return (string) $code;
            }
        }

        return 'USD';
    }

    /**
     * total_charge is the only amount checkout charges; it already contains
     * the fixed product charges and the handling fee, which are never added
     * again. With show_handling_fee_separately the fee is reported as its own
     * line (shipping_charge + handling_fee = total_charge); otherwise it is
     * included in shipping_charge and handling_fee is 0. breakdown keeps the
     * actual components for order records.
     *
     * Rate keys added for order records; not part of the API responses.
     */
    public const RECORD_ONLY_KEYS = ['shipping_charge', 'handling_fee', 'show_handling_fee_separately', 'breakdown', 'decimals'];

    /**
     * A rate (or a list of rates) as returned by the API: camelCase keys
     * only, without RECORD_ONLY_KEYS. totalCharge is the amount checkout
     * charges (it includes every part); shippingCharge + handlingFee =
     * totalCharge, where handlingFee is the actual handling fee and
     * shippingCharge everything else (method charge, e.g. default shipping
     * cost + matching range cost, and fixed product charges).
     * showHandlingFeeSeparately only says how the storefront displays them.
     */
    public static function responseRate(mixed $rate): mixed
    {
        if (!is_array($rate)) {
            return $rate;
        }
        if (array_is_list($rate)) {
            return array_map(fn ($item) => self::responseRate($item), $rate);
        }

        $response = array_diff_key($rate, array_flip(self::RECORD_ONLY_KEYS));

        if (array_key_exists('total_charge', $rate)) {
            // The rate currency's precision (recorded by withCharges); rates
            // without it are only cleaned of float noise.
            $decimals = isset($rate['decimals']) && is_numeric($rate['decimals']) ? (int) $rate['decimals'] : 6;
            $total = (float) $rate['total_charge'];
            // The breakdown keeps the fee also when it is shown combined
            // (then the record's handling_fee is 0).
            $handlingFee = (float) ($rate['breakdown']['handling_fee'] ?? $rate['handling_fee'] ?? 0);
            $handlingFee = min(max(0.0, $handlingFee), max(0.0, $total));
            $response['shippingCharge'] = round($total - $handlingFee, $decimals);
            $response['handlingFee'] = round($handlingFee, $decimals);
            $response['showHandlingFeeSeparately'] = (bool) ($rate['show_handling_fee_separately'] ?? false);
        }

        return \App\Support\ApiCase::toCamel($response);
    }

    /** $decimals: the rate currency's decimal places (recorded on the rate as "decimals"). */
    protected function withCharges(array $rate, float $total, float $fixedCharge, float $handlingFee, bool $separate, int $decimals): array
    {
        $total = round($total, $decimals);
        $handlingFee = round(min($handlingFee, $total), $decimals);

        return array_merge($rate, [
            'total_charge'                 => $total,
            'shipping_charge'              => $separate ? round($total - $handlingFee, $decimals) : $total,
            'handling_fee'                 => $separate ? $handlingFee : 0.0,
            'show_handling_fee_separately' => $separate,
            'decimals'                     => $decimals,
            'breakdown'                    => [
                'method_charge'        => round($total - $handlingFee - $fixedCharge, $decimals),
                'fixed_product_charge' => round($fixedCharge, $decimals),
                'handling_fee'         => $handlingFee,
            ],
        ]);
    }
}
