<?php

namespace App\Services;

use App\Models\Product;
use App\Services\FedEx\ShippingRateService;
use RuntimeException;

/** Recomputes a selected checkout shipping rate from tenant products and active server rates. */
class CheckoutShippingQuoteService
{
    public function quote(int $storeId, string $currency, array $items, array $destination, mixed $methodId, ?string $serviceType = null): array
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

        $weight = 0.0;
        $subtotal = 0.0;
        $count = 0;
        foreach ($items as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($productId < 1 || $quantity < 1) {
                throw new RuntimeException('Invalid product allocation for shipping quote.');
            }
            $product = Product::query()->where('store_id', $storeId)->find($productId);
            if (!$product) throw new RuntimeException('A checkout product is unavailable for shipping quote.');

            $price = $product->getAttribute('sale_price');
            $subtotal += (float) ($price !== null ? $price : $product->getAttribute('price')) * $quantity;
            $dimensions = $product->dimensions;
            if (is_string($dimensions)) $dimensions = json_decode($dimensions, true) ?: [];
            if (!is_array($dimensions)) $dimensions = [];
            $productWeight = (float) ($product->getAttribute('weight') ?: ($dimensions['weight'] ?? 0));
            $weight += $productWeight * $quantity;
            $count += $quantity;
        }

        $package = [
            'total_weight' => round($weight, 2),
            'weight_unit' => 'LB',
            'order_total' => round($subtotal, 2),
            'item_count' => $count,
            'package_value' => round($subtotal, 2),
        ];

        $response = app(ShippingRateService::class)->getCheckoutShippingRates(
            $destination,
            $package,
            $storeId,
            null,
            strtoupper($currency)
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
