<?php

namespace App\Services\Catalog;

/**
 * What chosen modifiers add to a product's price and weight. Percentages are
 * taken from the price before any modifier; a price never goes below zero.
 */
class ModifierPricing
{
    public static function price(float $basePrice, ?array $selections): float
    {
        $price = $basePrice;
        foreach ($selections ?? [] as $selection) {
            $adjustment = $selection['priceAdjustment'] ?? null;
            if ($adjustment) {
                $price += $adjustment['type'] === 'percent' ? $basePrice * $adjustment['value'] / 100 : $adjustment['value'];
            }
            $price += (float) ($selection['pickedPrice'] ?? 0);
        }

        return round(max(0.0, $price), 6);
    }

    public static function weight(float $baseWeight, ?array $selections): float
    {
        $weight = $baseWeight;
        foreach ($selections ?? [] as $selection) {
            $adjustment = $selection['weightAdjustment'] ?? null;
            if ($adjustment) {
                $weight += $adjustment['type'] === 'percent' ? $baseWeight * $adjustment['value'] / 100 : $adjustment['value'];
            }
            $weight += (float) ($selection['pickedWeight'] ?? 0);
        }

        return round(max(0.0, $weight), 4);
    }
}
