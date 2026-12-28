<?php

namespace App\Support;

/**
 * Display precision of an order's money values: the decimal places the
 * store configured for the order's currency (currencies.decimal_places via
 * CurrencyPrecision; the provider's minor unit for a currency the store
 * does not have). Amounts are stored and calculated at full precision
 * (decimal(…, 6)); they are rounded only here, when a response or document
 * shows them.
 *
 * Looked up once per store and currency per request (bound as scoped).
 */
class OrderMoney
{
    /** @var array<string, int> "storeId|CODE" => decimals */
    private array $decimals = [];

    /** Decimal places of the order's currency in its store. */
    public static function decimalsFor(mixed $order): int
    {
        return app(self::class)->decimals(data_get($order, 'store_id'), (string) (data_get($order, 'currency_code') ?? ''));
    }

    public function decimals(mixed $storeId, string $currencyCode): int
    {
        $code = strtoupper(trim($currencyCode));
        $key = $storeId . '|' . $code;
        if (!array_key_exists($key, $this->decimals)) {
            try {
                $this->decimals[$key] = $code === ''
                    ? \App\Services\CurrencyConverter::providerExponent(null)
                    : app(\App\Services\CurrencyPrecision::class)->decimals(is_numeric($storeId) ? (int) $storeId : null, $code);
            } catch (\Throwable) {
                $this->decimals[$key] = \App\Services\CurrencyConverter::providerExponent($code ?: null);
            }
        }

        return $this->decimals[$key];
    }

    /**
     * $value rounded to $decimals, keeping its JSON type: a numeric string
     * (a decimal column, e.g. "23.793000") stays a string ("23.793"), a
     * number stays a number, null and non-numeric values are unchanged.
     */
    public static function like(mixed $value, int $decimals): mixed
    {
        if ($value === null || !is_numeric($value)) {
            return $value;
        }
        $rounded = round((float) $value, $decimals);

        return is_string($value) ? number_format($rounded, $decimals, '.', '') : $rounded;
    }

    /** A number rounded to $decimals (null stays null). */
    public static function number(mixed $value, int $decimals): ?float
    {
        return $value === null || !is_numeric($value) ? null : round((float) $value, $decimals);
    }

    /**
     * The total to show for an order. $calculated (the checkout calculation's
     * amount) is used only while it equals the order's total.
     */
    public static function currentTotal(\App\Models\Order $order, mixed $calculated): float
    {
        $decimals = self::decimalsFor($order);
        $total = round((float) $order->total_amount, $decimals);

        return is_numeric($calculated) && abs((float) $calculated - $total) < 0.5 / (10 ** $decimals)
            ? (float) $calculated
            : $total;
    }
}
