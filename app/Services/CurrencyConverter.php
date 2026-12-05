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
    /**
     * Stripe's minor unit for currencies that do not use 2 decimals
     * (https://docs.stripe.com/currencies). A payment amount is always sent
     * in the provider's minor unit, whatever decimal_places the store
     * configured for display and storage.
     */
    private const PROVIDER_ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const PROVIDER_THREE_DECIMAL = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];
    /**
     * Charged in whole units only, but sent to Stripe as two-decimal values
     * whose decimals are always 00 (5 ISK = 500), for backward compatibility.
     */
    private const PROVIDER_WHOLE_UNITS_SENT_AS_TWO_DECIMAL = ['ISK', 'UGX'];

    /** Configured decimal places of a currency (0..6). */
    public function decimals(Currency $currency): int
    {
        return $this->decimalsOf($currency);
    }

    /** Decimals of the payment provider's (Stripe's) minor unit for a currency code. */
    public static function providerExponent(?string $code): int
    {
        $code = strtoupper((string) $code);
        if (in_array($code, self::PROVIDER_ZERO_DECIMAL, true)) {
            return 0;
        }

        return in_array($code, self::PROVIDER_THREE_DECIMAL, true) ? 3 : 2;
    }

    /**
     * Decimal point shift of the integer amount sent to Stripe. Equals
     * providerExponent() except for ISK and UGX: charged in whole units
     * (exponent 0) but sent as two-decimal values (5 UGX = 500).
     */
    public static function apiExponent(?string $code): int
    {
        return in_array(strtoupper((string) $code), self::PROVIDER_WHOLE_UNITS_SENT_AS_TWO_DECIMAL, true)
            ? 2
            : self::providerExponent($code);
    }

    /**
     * Decimals a card payment can be charged with: the configured precision,
     * capped at the provider's minor unit (GBP configured with 6 decimals is
     * charged with 2). The order total of a card payment is rounded to this
     * so the stored total equals the charge.
     */
    public function cardDecimals(Currency $currency): int
    {
        return min($this->decimalsOf($currency), self::providerExponent($currency->code));
    }

    /** Round to an explicit number of decimals (half-up, exact). */
    public function roundTo($amount, int $decimals): string
    {
        return (string) BigDecimal::of($this->normalize($amount))
            ->toScale(max(0, min(6, $decimals)), RoundingMode::HALF_UP);
    }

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

    /**
     * Integer minor units for the payment provider (cents for USD/GBP, yen
     * for JPY, fils for KWD): the provider's exponent, never the configured
     * decimal_places (GBP configured with 6 decimals is still charged in
     * pence). Rounded half-up to that unit.
     */
    public function toMinorUnits($amount, Currency|string $currency): int
    {
        $code = $currency instanceof Currency ? $currency->code : $currency;

        // Rounded to what can be charged, then shifted to Stripe's unit
        // (ISK/UGX: whole units, sent ×100).
        return BigDecimal::of($this->normalize($amount))
            ->toScale(self::providerExponent($code), RoundingMode::HALF_UP)
            ->withPointMovedRight(self::apiExponent($code))
            ->toInt();
    }

    /** Provider minor units back to a decimal amount (exact). */
    public function fromMinorUnits(int|string|null $minor, Currency|string $currency): string
    {
        $exponent = self::apiExponent($currency instanceof Currency ? $currency->code : $currency);

        return (string) BigDecimal::of($this->normalize($minor ?? 0))
            ->withPointMovedLeft($exponent)
            ->toScale($exponent);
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
        // Unset decimal_places: the provider's minor unit for the code.
        if ($currency->decimal_places === null || $currency->decimal_places === '') {
            return self::providerExponent($currency->code);
        }

        return max(0, min(6, (int) $currency->decimal_places));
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
