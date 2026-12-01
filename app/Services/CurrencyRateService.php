<?php

namespace App\Services;

use App\Models\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Exchange rates, BigCommerce-style.
 *
 * Every currency's exchange_rate means "1 store default currency = X of this
 * currency". The default currency's own rate is always 1. Rates are read
 * from the Frankfurter API (the same source the dashboard
 * "Get current rate" button already uses).
 */
class CurrencyRateService
{
    private const API_BASE = 'https://api.frankfurter.dev/v2';

    /** exchange_rate is decimal(15,6): reject values it cannot store. */
    private const MAX_RATE = 999999999.0;

    public const PROVIDER = Currency::RATE_SOURCE_PROVIDER;

    public static function isValidRate($rate): bool
    {
        return is_numeric($rate)
            && is_finite((float) $rate)
            && (float) $rate >= 0.000001
            && (float) $rate <= self::MAX_RATE;
    }

    /**
     * Live rate for 1 $from = X $to. Returns null when the API has no rate.
     */
    public function fetchRate(string $from, string $to): ?float
    {
        $from = strtoupper($from);
        $to   = strtoupper($to);

        if ($from === $to) {
            return 1.0;
        }

        try {
            $response = Http::timeout(10)->get(self::API_BASE . "/rate/{$from}/{$to}");
            $rate = $response->successful() ? $response->json('rate') : null;

            return self::isValidRate($rate) ? (float) $rate : null;
        } catch (Throwable $e) {
            Log::warning('Currency rate fetch failed', ['from' => $from, 'to' => $to, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Live rates for 1 $base = X of each quote code, in one API call.
     * Codes the API does not know are left out of the result.
     *
     * @param  string[]  $quotes
     * @return array<string, float>  code => rate
     */
    public function fetchRates(string $base, array $quotes): array
    {
        $base   = strtoupper($base);
        $quotes = array_values(array_unique(array_filter(
            array_map(fn($code) => strtoupper((string) $code), $quotes),
            fn($code) => $code !== $base && strlen($code) === 3
        )));

        if ($quotes === []) {
            return [];
        }

        try {
            $response = Http::timeout(15)->get(self::API_BASE . '/rates', [
                'base'   => $base,
                'quotes' => implode(',', $quotes),
            ]);

            if (!$response->successful()) {
                Log::warning('Currency rates fetch failed', ['base' => $base, 'status' => $response->status()]);
                return [];
            }

            $rates = [];
            foreach ((array) $response->json() as $row) {
                $code = strtoupper((string) ($row['quote'] ?? ''));
                $rate = $row['rate'] ?? null;
                if ($code !== '' && self::isValidRate($rate)) {
                    $rates[$code] = (float) $rate;
                }
            }

            return $rates;
        } catch (Throwable $e) {
            Log::warning('Currency rates fetch failed', ['base' => $base, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Re-express every rate of the store relative to its current default
     * currency, so the default's rate becomes exactly 1.
     *
     * Needed when the default changes (or for legacy data whose rates were
     * saved against another base). Each rate is divided by the default's
     * current rate. Returns the number of currencies changed; 0 when the
     * default is already 1 or the store has no usable default.
     */
    public function rebaseToDefault(int $storeId): int
    {
        return DB::connection('tenant')->transaction(function () use ($storeId) {
            $currencies = Currency::where('store_id', $storeId)->lockForUpdate()->get();
            $default    = $currencies->firstWhere('is_default', true);

            if (!$default) {
                return 0;
            }

            $divisor = (float) $default->exchange_rate;

            if ($divisor <= 0 || abs($divisor - 1.0) < 0.0000005) {
                if ($divisor <= 0) {
                    $default->update(['exchange_rate' => 1]);
                }
                return 0;
            }

            $changed = 0;
            foreach ($currencies as $currency) {
                $newRate = $currency->is($default)
                    ? 1.0
                    : round(((float) $currency->exchange_rate) / $divisor, 6);

                if ($newRate <= 0) {
                    // Keep a positive rate; decimal(15,6) cannot hold smaller.
                    $newRate = 0.000001;
                }

                // rate_source is kept: a recalculated manual rate stays manual.
                $currency->update(['exchange_rate' => $newRate, 'rate_updated_at' => now()]);
                $changed++;
            }

            return $changed;
        });
    }

    /**
     * Refresh the rates of the store's automatically updated currencies.
     *
     * BigCommerce rule: only display-only currencies (transacting currency =
     * default) can update automatically; transactional currencies keep the
     * static rate the merchant set. The default currency stays at 1.
     *
     * @return array{updated: string[], missing: string[]}
     */
    public function refreshAutoRates(int $storeId): array
    {
        $default = Currency::where('store_id', $storeId)->where('is_default', true)->first();

        if (!$default) {
            return ['updated' => [], 'missing' => []];
        }

        $targets = Currency::where('store_id', $storeId)
            ->where('is_default', false)
            ->where('is_transactional', false)
            ->where('auto_update', true)
            ->get();

        if ($targets->isEmpty()) {
            return ['updated' => [], 'missing' => []];
        }

        $rates   = $this->fetchRates($default->code, $targets->pluck('code')->all());
        $updated = [];
        $missing = [];
        $now     = now();

        foreach ($targets as $currency) {
            $code = strtoupper($currency->code);

            if (!isset($rates[$code])) {
                // Keep the last valid rate; record the failed attempt only.
                $currency->update([
                    'rate_last_attempt_at' => $now,
                    'rate_last_error'      => "No live rate available for {$default->code}→{$code}.",
                ]);
                $missing[] = $code;
                continue;
            }

            $currency->update([
                'exchange_rate'        => round($rates[$code], 6),
                'rate_source'          => self::PROVIDER,
                'rate_updated_at'      => $now,
                'rate_last_attempt_at' => $now,
                'rate_last_error'      => null,
            ]);
            $updated[] = $code;
        }

        if ($missing !== []) {
            Log::warning('Currency auto-update: no live rate, kept previous rate', [
                'store_id' => $storeId,
                'base'     => $default->code,
                'codes'    => $missing,
            ]);
        }

        return ['updated' => $updated, 'missing' => $missing];
    }

    /**
     * Manual "refresh now" for one currency (merchant action). Allowed for
     * any non-default currency: for a transactional currency this is the
     * same as "Get current rate" + save, i.e. the merchant explicitly sets
     * the static rate from the live value.
     *
     * @return array{ok: bool, rate: ?float, error: ?string}
     */
    public function refreshOne(Currency $currency): array
    {
        if ($currency->is_default) {
            return ['ok' => true, 'rate' => 1.0, 'error' => null];
        }

        $default = Currency::where('store_id', $currency->store_id)->where('is_default', true)->first();

        if (!$default) {
            return ['ok' => false, 'rate' => null, 'error' => 'No default currency found.'];
        }

        $rate = $this->fetchRate($default->code, $currency->code);
        $now  = now();

        if ($rate === null) {
            $error = "No live rate available for {$default->code}→{$currency->code}.";
            $currency->update(['rate_last_attempt_at' => $now, 'rate_last_error' => $error]);

            return ['ok' => false, 'rate' => null, 'error' => $error];
        }

        $currency->update([
            'exchange_rate'        => round($rate, 6),
            'rate_source'          => self::PROVIDER,
            'rate_updated_at'      => $now,
            'rate_last_attempt_at' => $now,
            'rate_last_error'      => null,
        ]);

        return ['ok' => true, 'rate' => round($rate, 6), 'error' => null];
    }
}
