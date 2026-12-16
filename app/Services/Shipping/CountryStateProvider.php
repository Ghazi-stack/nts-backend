<?php

namespace App\Services\Shipping;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Countries and states/provinces of the npm package country-state-city, the
 * only source of both lists. PHP cannot import an npm package, so
 * scripts/country-state-data.cjs is run with Node and prints the data.
 *
 * The output only changes with the package, so it is cached under the
 * installed package version: Node runs once for the countries and once per
 * requested country. Failures are never cached.
 */
class CountryStateProvider
{
    private const PACKAGE_JSON = 'node_modules/country-state-city/package.json';

    private const CACHE_DAYS = 30;

    /**
     * Every country, in the package's order.
     *
     * @return list<array{label: string, value: string}>
     *
     * @throws RuntimeException when the package cannot be read
     */
    public function countries(): array
    {
        return $this->cached('countries', function () {
            $countries = $this->run(['countries']);
            if ($countries === []) {
                throw new RuntimeException('country-state-city returned no countries.');
            }

            return $countries;
        });
    }

    /**
     * The states/provinces of one country; empty when it has none, null when
     * the package does not know the country.
     *
     * @return list<array{label: string, value: string}>|null
     *
     * @throws RuntimeException when the package cannot be read
     */
    public function states(string $countryCode): ?array
    {
        if (!in_array($countryCode, array_column($this->countries(), 'value'), true)) {
            return null;
        }

        return $this->cached("states:{$countryCode}", fn () => $this->run(['states', $countryCode]));
    }

    private function cached(string $key, callable $load): array
    {
        return Cache::remember(
            "country-state-city:{$this->packageVersion()}:{$key}",
            now()->addDays(self::CACHE_DAYS),
            $load
        );
    }

    private function packageVersion(): string
    {
        $path = base_path(self::PACKAGE_JSON);
        $version = is_file($path) ? (json_decode((string) file_get_contents($path), true)['version'] ?? null) : null;

        return is_string($version)
            ? $version
            : throw new RuntimeException('The npm package country-state-city is not installed. Run npm ci.');
    }

    /** @return list<array{label: string, value: string}> */
    private function run(array $arguments): array
    {
        $result = Process::path(base_path())
            ->timeout((int) config('services.node.timeout', 10))
            ->run([config('services.node.binary', 'node'), base_path('scripts/country-state-data.cjs'), ...$arguments]);

        $options = $result->successful() ? json_decode($result->output(), true) : null;
        if (!is_array($options)) {
            throw new RuntimeException('country-state-city could not be read with Node: ' . trim($result->errorOutput()));
        }

        return $options;
    }
}
