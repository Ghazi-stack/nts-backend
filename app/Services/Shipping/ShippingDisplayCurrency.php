<?php

namespace App\Services\Shipping;

use App\Models\Currency;
use Illuminate\Support\Facades\Log;

/**
 * Currency rules shared by the checkout rates endpoint and the saved cart
 * shipping rate, so a selected rate is saved with the amount and currency
 * the shopper was shown.
 *
 * BigCommerce display-only currencies are charged in the store default:
 * rates are quoted in the default (charge) currency, then shown in the
 * selected currency with the store's saved exchange rate. Transactional and
 * default currencies are quoted directly in the selected currency.
 *
 * A converted rate keeps both amounts:
 *  - total_charge / currency:      amount and code the shopper sees;
 *  - chargeTotal / chargeCurrency: the quoted amount and the currency it
 *    is charged in.
 */
class ShippingDisplayCurrency
{
    /**
     * @return array{0: string, 1: ?Currency, 2: ?Currency}
     *         [currency to quote rates in, display Currency|null, charge Currency|null].
     *         Display and charge are set only for a display-only currency.
     */
    public function resolve($storeId, string $currency): array
    {
        $currency = strtoupper($currency);

        try {
            $selected = Currency::where('store_id', $storeId)
                ->where('code', $currency)
                ->where('enabled', true)
                ->first();

            if (!$selected || !$selected->isDisplayOnly()) {
                return [$currency, null, null];
            }

            $default = $this->defaultCurrency($storeId);

            return $default ? [$default->code, $selected, $default] : [$currency, null, null];
        } catch (\Throwable $e) {
            // Currency lookup must never block shipping rates: keep the old behaviour.
            Log::warning('Shipping currency lookup failed', ['store_id' => $storeId, 'currency' => $currency, 'error' => $e->getMessage()]);

            return [$currency, null, null];
        }
    }

    /** The store's enabled default currency, if any. */
    public function defaultCurrency($storeId): ?Currency
    {
        return Currency::where('store_id', $storeId)
            ->where('is_default', true)
            ->where('enabled', true)
            ->first();
    }

    /**
     * One charge-currency rate shown in the display currency (same ratio and
     * rounding as the rates list). total_charge becomes the display amount;
     * chargeTotal / chargeCurrency keep the charged amount.
     */
    public function convertRate(array $rate, Currency $display, Currency $charge): array
    {
        if (!isset($rate['total_charge'])) {
            return $rate;
        }

        $chargeRate = (float) $charge->exchange_rate > 0 ? (float) $charge->exchange_rate : 1.0;
        $ratio = (float) $display->exchange_rate / $chargeRate;
        $decimals = app(\App\Services\CurrencyConverter::class)->decimals($display);
        $chargeTotal = (float) $rate['total_charge'];
        $toDisplay = fn ($amount) => round((float) $amount * $ratio, $decimals);

        $rate['chargeTotal'] = $chargeTotal;
        $rate['chargeCurrency'] = $charge->code;
        $rate['total_charge'] = $toDisplay($chargeTotal);
        $rate['currency'] = $display->code;

        // The parts are shown in the display currency too, and still add up
        // to total_charge (the shipping charge takes the rounding remainder).
        if (isset($rate['handling_fee'])) {
            $rate['handling_fee'] = min($toDisplay($rate['handling_fee']), $rate['total_charge']);
            $rate['shipping_charge'] = round($rate['total_charge'] - $rate['handling_fee'], $decimals);
        }
        if (isset($rate['breakdown']) && is_array($rate['breakdown'])) {
            $breakdown = array_map($toDisplay, $rate['breakdown']);
            $breakdown['method_charge'] = round(
                $rate['total_charge'] - ($breakdown['fixed_product_charge'] ?? 0) - ($breakdown['handling_fee'] ?? 0),
                $decimals
            );
            $rate['breakdown'] = $breakdown;
        }
        if (array_key_exists('decimals', $rate)) {
            $rate['decimals'] = $decimals;
        }

        return $rate;
    }
}
