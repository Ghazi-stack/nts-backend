<?php

namespace App\Services;

/**
 * Global (platform-wide, read-only) currency metadata.
 *
 * Source: resources/data/currency-catalog.json, generated from Unicode CLDR
 * (currency names, symbols, display decimal places, and the countries where
 * each currency is currently legal tender). Store-specific settings stay in
 * each tenant's `currencies` table.
 *
 * Decimal/thousands separators and symbol placement are locale conventions,
 * not currency properties, so the catalog does not define them; stores
 * configure them per currency.
 */
class CurrencyCatalog
{
    private ?array $data = null;

    private function load(): array
    {
        if ($this->data === null) {
            $json = json_decode((string) file_get_contents(resource_path('data/currency-catalog.json')), true);
            $this->data = is_array($json) ? $json : ['source' => null, 'currencies' => []];
        }

        return $this->data;
    }

    /** @return array<int, array> */
    public function all(): array
    {
        return $this->load()['currencies'] ?? [];
    }

    public function source(): ?string
    {
        return $this->load()['source'] ?? null;
    }

    public function find(string $code): ?array
    {
        $code = strtoupper(trim($code));

        foreach ($this->all() as $currency) {
            if ($currency['code'] === $code) {
                return $currency;
            }
        }

        return null;
    }

    public function exists(string $code): bool
    {
        return $this->find($code) !== null;
    }

    /** Every ISO 3166-1 alpha-2 country code that uses at least one catalog currency. */
    public function countryCodes(): array
    {
        $codes = [];
        foreach ($this->all() as $currency) {
            foreach ($currency['countries'] as $country) {
                $codes[$country['code']] = true;
            }
        }

        return array_keys($codes);
    }

    public function isCountry(string $countryCode): bool
    {
        return in_array(strtoupper(trim($countryCode)), $this->countryCodes(), true);
    }

    /** Currency codes in current use in a country (a country can have several). */
    public function currenciesForCountry(string $countryCode): array
    {
        $countryCode = strtoupper(trim($countryCode));
        $codes = [];

        foreach ($this->all() as $currency) {
            foreach ($currency['countries'] as $country) {
                if ($country['code'] === $countryCode) {
                    $codes[] = $currency['code'];
                    break;
                }
            }
        }

        return $codes;
    }
}
