<?php

namespace App\Casts;

use App\Services\CurrencyPrecision;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Money column cast that keeps the currency's own precision.
 *
 * Replaces "decimal:2", which cut every amount to 2 decimals (PKR at 3 or
 * GBP at 6 lost digits on save and on read). Values are kept up to the
 * column's 6 decimals; amounts are rounded to the applicable currency's
 * decimal_places before they are saved.
 *
 * Read values are numeric strings shown with at least the store default
 * currency's decimal_places, and the minimum is 0, not 2:
 *  - USD (2): "12.50", "5.125" when the amount has more digits;
 *  - JPY (0): "1000";
 *  - PKR (3): "12.500".
 * The minimum can be 0 (a 0-decimal currency shows no ".00"). Without a
 * configured default currency it is the provider unit (2), as before.
 */
class MoneyDecimal implements CastsAttributes
{
    private const MAX_DECIMALS = 6;

    /** @var array<string, int> store id => default currency decimals (per request) */
    private static array $minimumByStore = [];

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::normalize($value, self::minimumDecimals($model));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null || $value === '' ? null : self::normalize($value, 0);
    }

    /** "12.500000" -> "12.50" (minimum 2), "1000.000000" -> "1000" (minimum 0), "5.125" -> "5.125". */
    public static function normalize(mixed $value, int $minimumDecimals = 0): string
    {
        $decimal = BigDecimal::of(is_float($value) ? sprintf('%.' . self::MAX_DECIMALS . 'F', $value) : trim((string) $value))
            ->toScale(self::MAX_DECIMALS, RoundingMode::HALF_UP);
        [$whole, $fraction] = array_pad(explode('.', (string) $decimal, 2), 2, '');
        $fraction = str_pad(rtrim($fraction, '0'), max(0, min(self::MAX_DECIMALS, $minimumDecimals)), '0');

        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }

    /** Clears the per-request cache (tests, or after a currency setting changes). */
    public static function flushCache(): void
    {
        self::$minimumByStore = [];
    }

    /** The store default currency's decimal_places (provider unit, 2, when not configured). */
    private static function minimumDecimals(Model $model): int
    {
        $storeId = $model->getAttribute('store_id');
        if (($storeId === null || $storeId === '') && function_exists('current_store_id')) {
            try {
                $storeId = current_store_id();
            } catch (\Throwable) {
                $storeId = null;
            }
        }
        $key = (string) $storeId;
        if (!array_key_exists($key, self::$minimumByStore)) {
            self::$minimumByStore[$key] = app(CurrencyPrecision::class)->defaultDecimals($storeId);
        }

        return self::$minimumByStore[$key];
    }
}
