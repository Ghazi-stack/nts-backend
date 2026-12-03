<?php

namespace App\Services\FedEx;

use App\Models\ShippingZone;
use App\Models\StoreShippingAddress;
use Illuminate\Support\Facades\Log;
use App\Services\CurrencyConversionService;
use App\Services\Shipping\ShippingZoneMatcher;

class ShippingRateService
{
    protected FedExRateService $fedexRateService;

    protected ?ShippingZoneMatcher $zoneMatcher = null;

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
    public function getCheckoutShippingRates(array $destination, array $packageInfo, ?int $storeId = null, ?array $origin = null, ?string $currency = null): array
    {
        $allRates = [];

        // Origin address: Database se lo (store ke against), nahi mila to .env fallback
        if (!$origin) {
            $storeAddress = StoreShippingAddress::getActive($storeId);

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

        $methods = $zone->activeShippingMethods()
            ->when($storeId, fn($q) => $q->where('store_id', $storeId))
            ->with('fedexConfiguration')
            ->get();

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

        foreach ($methods as $method) {
            // Static methods
            if (!$method->isFedexRealtime()) {
                $staticRate = $method->calculateStaticRate(
                    (float) ($packageInfo['order_total'] ?? 0),
                    (float) ($packageInfo['total_weight'] ?? 0),
                    (int) ($packageInfo['item_count'] ?? 1)
                );

                if ($staticRate !== null) {
                    $targetCurrency = strtoupper($currency ?: 'USD');
                    // $allRates[] = [
                    //     'method_id'     => $method->id,
                    //     'method_type'   => $method->method_type,
                    //     'display_name'  => $method->display_name,
                    //     'total_charge'  => round($staticRate, 2),
                    //     'currency'      => 'USD',
                    //     'transit_days'  => null,
                    //     'delivery_date' => null,
                    //     'service_type'  => $method->method_type,
                    //     'is_fedex'      => false,
                    // ];

                    try {
                        $convertedRate = $this->currencyConversionService->convert(
                            (float) $staticRate,
                            'USD', // Base currency of your configured shipping prices
                            $targetCurrency
                        );

                        $allRates[] = [
                            'method_id'     => $method->id,
                            'method_type'   => $method->method_type,
                            'display_name'  => $method->display_name,
                            'total_charge'  => $convertedRate,
                            'currency'      => $targetCurrency,
                            'transit_days'  => null,
                            'delivery_date' => null,
                            'service_type'  => $method->method_type,
                            'is_fedex'      => false,
                        ];
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::error(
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
                        return [
                            'success' => false,
                            'code' => 'SHIPPING_CURRENCY_CONVERSION_FAILED',
                            'error' => 'Shipping rates could not be converted to the selected currency.',
                            'zone' => $zoneSummary,
                            'origin' => $origin,
                            'rates' => [],
                        ];
                    }
                }
                continue;
            }

            // FedEx Real-time Rates
            $fedexConfig = $method->fedexConfiguration;
            if (!$fedexConfig || !$fedexConfig->is_connected) {
                Log::warning('FedEx method not connected', ['method_id' => $method->id]);
                continue;
            }

            $shipmentData = [
                'origin_postal_code'       => $origin['postal_code'],
                'origin_country_code'      => $origin['country_code'],
                'origin_state'             => $origin['state'] ?? null,
                'origin_city'              => $origin['city'] ?? null,
                'destination_postal_code'  => $destination['postal_code'] ?? null,
                'destination_country_code' => $destination['country_code'],
                'destination_state'        => $destination['state'] ?? null,
                'destination_city'         => $destination['city'] ?? null,
                'total_weight'             => $packageInfo['total_weight'] ?? 1.0,
                'weight_unit'              => $packageInfo['weight_unit'] ?? 'LB',
                'package_length'           => $packageInfo['package_length'] ?? null,
                'package_width'            => $packageInfo['package_width'] ?? null,
                'package_height'           => $packageInfo['package_height'] ?? null,
                'dimension_unit'           => $packageInfo['dimension_unit'] ?? 'IN',
                'package_value'            => $packageInfo['package_value'] ?? $packageInfo['order_total'] ?? null,
            ];
            

            $fedexResult = $this->fedexRateService->getRates($fedexConfig, $shipmentData, $currency);

            if ($fedexResult['success']) {
                foreach ($fedexResult['rates'] as $rate) {
                    $allRates[] = array_merge($rate, [
                        'method_id'   => $method->id,
                        'method_type' => 'fedex_realtime',
                        'is_fedex'    => true,
                    ]);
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
}
