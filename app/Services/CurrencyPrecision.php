<?php

namespace App\Services;

use App\Models\Currency;

/**
 * Currency precision for code that knows a store and a currency code but not
 * the Currency model (order records, emails, exports, webhooks, shipping).
 *
 * The precision is the store's own currencies.decimal_places for that code
 * (tenant-scoped by store_id), so changing the setting changes rounding and
 * formatting without code changes. A code the store has not configured falls
 * back to the payment provider's minor unit for it (2 for most currencies,
 * 0 for JPY, 3 for KWD), never to a fixed precision for every currency.
 *
 * Lookups are cached per store and code for the lifetime of one instance
 * (resolve a new one per operation, e.g. one export or one email).
 */
class CurrencyPrecision
{
    /** @var array<string, ?Currency> */
    private array $currencies = [];

    public function __construct(private CurrencyConverter $converter)
    {
    }

    /** This store's currency for a code (enabled or not), or null. */
    public function currency(int|string|null $storeId, ?string $code): ?Currency
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '' || $storeId === null || $storeId === '') {
            return null;
        }

        $key = $storeId . '|' . $code;
        if (!array_key_exists($key, $this->currencies)) {
            try {
                $this->currencies[$key] = Currency::query()
                    ->where('store_id', $storeId)
                    ->where('code', $code)
                    ->first();
            } catch (\Throwable) {
                // No currencies table (or connection): provider fallback.
                $this->currencies[$key] = null;
            }
        }

        return $this->currencies[$key];
    }

    /** This store's default currency, or null. */
    public function defaultCurrency(int|string|null $storeId): ?Currency
    {
        if ($storeId === null || $storeId === '') {
            return null;
        }

        $key = $storeId . '|*default';
        if (!array_key_exists($key, $this->currencies)) {
            try {
                $this->currencies[$key] = Currency::query()
                    ->where('store_id', $storeId)
                    ->where('is_default', true)
                    ->first();
            } catch (\Throwable) {
                $this->currencies[$key] = null;
            }
        }

        return $this->currencies[$key];
    }

    /** Configured decimals of the store's currency code (provider unit when not configured). */
    public function decimals(int|string|null $storeId, ?string $code): int
    {
        $currency = $this->currency($storeId, $code);

        return $currency
            ? $this->converter->decimals($currency)
            : CurrencyConverter::providerExponent($code);
    }

    /** Decimals of the store default currency (the currency of product prices and shipping settings). */
    public function defaultDecimals(int|string|null $storeId): int
    {
        $default = $this->defaultCurrency($storeId);

        return $default
            ? $this->converter->decimals($default)
            : CurrencyConverter::providerExponent(null);
    }

    /** Amount rounded to the store currency's precision (half-up). */
    public function round($amount, int|string|null $storeId, ?string $code): float
    {
        return (float) $this->converter->roundTo($amount ?? 0, $this->decimals($storeId, $code));
    }

    /** Plain number with the currency's decimals ("1,234.567" for PKR at 3). */
    public function number($amount, int|string|null $storeId, ?string $code, string $thousands = ','): string
    {
        $decimals = $this->decimals($storeId, $code);

        return number_format((float) $this->converter->roundTo($amount ?? 0, $decimals), $decimals, '.', $thousands);
    }

    /**
     * Display string with the store's own currency formatting (symbol, its
     * position, separators, decimals). Without a configured currency:
     * "{$symbol}{number}" with the provider precision.
     */
    public function format($amount, int|string|null $storeId, ?string $code, ?string $symbol = null): string
    {
        $currency = $this->currency($storeId, $code);
        if ($currency) {
            if ($symbol !== null && $symbol !== '') {
                $currency = (clone $currency)->forceFill(['symbol' => $symbol]);
            }

            return $this->converter->format($amount ?? 0, $currency);
        }

        $number = $this->number($amount, $storeId, $code);

        return ($symbol ?? strtoupper((string) $code) . ' ') . $number;
    }
}
