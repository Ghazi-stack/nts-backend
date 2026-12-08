<?php

namespace App\Services;

use App\Models\Product;
use App\Services\FedEx\ShippingRateService;
use App\Services\Shipping\ShippingPackageBuilder;
use RuntimeException;

/** Recomputes a selected checkout shipping rate from tenant products and active server rates. */
class CheckoutShippingQuoteService
{
    /**
     * @param float $discount merchandise discount (base currency) for methods
     *        that evaluate the discounted subtotal; 0 when there is none.
     */
    private ?ShippingRateService $rateService = null;

    /**
     * Runs several quotes (the destinations of a multi-address order) as one
     * scope: the store's shipping settings are read once and forgotten after.
     */
    public function withinQuote(callable $work): mixed
    {
        $this->rateService ??= app(ShippingRateService::class);

        return $this->rateService->withinQuote($work);
    }

    /** $onlySelected: quote only the selected method/service (order-calculate). */
    public function quote(int $storeId, string $currency, array $items, array $destination, mixed $methodId, ?string $serviceType = null, float $discount = 0.0, bool $onlySelected = false): array
    {
        $destination['country_code'] = $destination['country_code'] ?? $destination['countryCode'] ?? null;
        $destination['postal_code'] = $destination['postal_code'] ?? $destination['postalCode'] ?? null;
        unset($destination['countryCode'], $destination['postalCode']);
        if (!is_numeric($methodId) || (int) $methodId < 1) {
            throw new RuntimeException('A valid server-resolved shipping method is required.');
        }
        if (empty($destination['country_code'])) {
            throw new RuntimeException('A destination country is required to verify shipping.');
        }

        // Same package rules as every checkout path (store products only).
        $package = app(ShippingPackageBuilder::class)->build($storeId, $items, $discount);

        // One rate service per quote service: a multi-address quote reads the
        // store's shipping settings once for all of its destinations.
        $this->rateService ??= app(ShippingRateService::class);
        $response = $this->rateService->getCheckoutShippingRates(
            $destination,
            $package,
            $storeId,
            null,
            strtoupper($currency),
            $onlySelected ? (int) $methodId : null,
            $onlySelected ? $serviceType : null
        );
        if (($response['success'] ?? false) !== true) {
            throw new RuntimeException(($response['code'] ?? '') === 'SHIPPING_CURRENCY_CONVERSION_FAILED'
                ? 'Shipping rates could not be converted to the selected currency.'
                : 'Shipping is unavailable for this destination and order.');
        }

        foreach ($response['rates'] ?? [] as $rate) {
            if ((int) ($rate['method_id'] ?? 0) !== (int) $methodId) continue;
            if ($serviceType !== null && $serviceType !== '' && (string) ($rate['service_type'] ?? '') !== $serviceType) continue;
            if (!is_numeric($rate['total_charge'] ?? null) || (float) $rate['total_charge'] < 0) continue;
            return $rate;
        }

        throw new RuntimeException('The selected shipping method is not available for this destination.');
    }
}
