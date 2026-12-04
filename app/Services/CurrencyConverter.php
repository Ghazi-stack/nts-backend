<?php

namespace App\Services;

use App\Models\Currency;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Central money conversion for store currencies.
 *
 * Rate convention (one convention everywhere):
 *     currencies.exchange_rate = how many units of THIS currency equal
 *     1 unit of the store DEFAULT currency. The default currency's rate is 1.
 *
 *     Example: default GBP, PKR rate 364.874523
 *              £100  → 100 × 364.874523 = Rs 36,487.45
 *              Rs 36,487.45 → 36,487.45 ÷ 364.874523 = £100.00
 *
 * Arithmetic uses exact decimals (brick/math). The result is rounded once,
 * after conversion, half-up, to the target currency's decimal_places — the
 * same rule as PHP round() used by the existing checkout code
 * (round($price * $rate, $decimalPlaces)), so totals stay identical.
 */
class CurrencyConverter
{
    /** Default-currency amount → target currency (rounded to its decimals). */
    public function fromDefault($amount, Currency $target): string
    {
        return $this->multiply($amount, (string) $this->rateOf($target), $this->decimalsOf($target));
    }

    /** Target-currency amount → default currency (reverse; only where needed). */
    public function toDefault($amount, Currency $source, Currency $default): string
    {
        $rate = BigDecimal::of((string) $this->rateOf($source));

        if ($rate->isZero()) {
            throw new \InvalidArgumentException('Exchange rate must be greater than zero.');
        }

        return (string) BigDecimal::of($this->normalize($amount))
            ->dividedBy($rate, $this->decimalsOf($default), RoundingMode::HALF_UP);
    }

    /**
     * Amount in one store currency → another store currency, through the
     * default currency, rounded once to the target's decimals.
     */
    public function between($amount, Currency $source, Currency $target): string
    {
        $sourceRate = BigDecimal::of($this->rateOf($source));
        if ($sourceRate->isZero()) {
            throw new \InvalidArgumentException('Exchange rate must be greater than zero.');
        }

        return (string) BigDecimal::of($this->normalize($amount))
            ->multipliedBy(BigDecimal::of($this->rateOf($target)))
            ->dividedBy($sourceRate, $this->decimalsOf($target), RoundingMode::HALF_UP);
    }

    /**
     * The currency's rate against the default currency ('1' for the default
     * currency). Throws when a non-default currency has no valid rate, so a
     * missing rate is never treated as zero.
     */
    public function rate(Currency $currency): string
    {
        return $this->rateOf($currency);
    }

    /** Unrounded conversion, for intermediate calculations. */
    public function fromDefaultExact($amount, Currency $target): string
    {
        return (string) BigDecimal::of($this->normalize($amount))
            ->multipliedBy(BigDecimal::of((string) $this->rateOf($target)));
    }

    /** Round an amount to a currency's decimal places (half-up). */
    public function round($amount, Currency $currency): string
    {
        return (string) BigDecimal::of($this->normalize($amount))
            ->toScale($this->decimalsOf($currency), RoundingMode::HALF_UP);
    }

    /** Integer minor units (e.g. cents) for payment providers. */
    public function toMinorUnits($amount, Currency $currency): int
    {
        return BigDecimal::of($this->round($amount, $currency))
            ->withPointMovedRight($this->decimalsOf($currency))
            ->toInt();
    }

    /**
     * Display string using the currency's own formatting settings
     * (symbol, symbol location, decimal + thousands separators, decimals).
     */
    public function format($amount, Currency $currency): string
    {
        $decimals = $this->decimalsOf($currency);
        $rounded  = BigDecimal::of($this->round($amount, $currency));
        $negative = $rounded->isNegative();
        $abs      = (string) $rounded->abs();

        [$int, $frac] = array_pad(explode('.', $abs, 2), 2, '');
        $int = strrev(implode($currency->thousands_token ?? ',', str_split(strrev($int), 3)));

        $number = $decimals > 0
            ? $int . ($currency->decimal_token ?? '.') . str_pad($frac, $decimals, '0')
            : $int;

        $symbol = $currency->symbol ?: $currency->code;
        $text   = ($currency->symbol_location ?? 'left') === 'right'
            ? $number . ' ' . $symbol
            : $symbol . $number;

        return $negative ? '-' . $text : $text;
    }

    private function multiply($amount, string $rate, int $decimals): string
    {
        return (string) BigDecimal::of($this->normalize($amount))
            ->multipliedBy(BigDecimal::of($rate))
            ->toScale($decimals, RoundingMode::HALF_UP);
    }

    private function rateOf(Currency $currency): string
    {
        if ($currency->is_default) {
            return '1';
        }

        $rate = (string) $currency->exchange_rate;

        if (!is_numeric($rate) || (float) $rate <= 0) {
            throw new \InvalidArgumentException("Currency {$currency->code} has no valid exchange rate.");
        }

        return $rate;
    }

    private function decimalsOf(Currency $currency): int
    {
        return max(0, min(6, (int) ($currency->decimal_places ?? 2)));
    }

    private function normalize($amount): string
    {
        if ($amount === null || $amount === '') {
            return '0';
        }

        if (is_float($amount)) {
            // Avoid binary float artefacts such as 0.1 → 0.1000000000000000055.
            return rtrim(rtrim(sprintf('%.10F', $amount), '0'), '.') ?: '0';
        }

        if (!is_numeric($amount)) {
            throw new \InvalidArgumentException('Amount must be numeric.');
        }

        return (string) $amount;
    }
}
