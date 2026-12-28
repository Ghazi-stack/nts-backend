<?php

namespace App\Support;

/**
 * The tracking carrier codes BigCommerce accepts in a tracking-number
 * import ("tracking_carrier"), from BigCommerce's published list
 * (github.com/bigcommerce/dev-docs, assets/csv/tracking_carrier_values.csv),
 * kept in resources/data/bigcommerce-tracking-carriers.csv.
 *
 * A code that appears twice keeps its first company name.
 */
final class TrackingCarriers
{
    private const FILE = 'data/bigcommerce-tracking-carriers.csv';

    /** @var array<string, string>|null code => company name */
    private static ?array $carriers = null;

    /** @return array<string, string> code => company name, in file order */
    public static function all(): array
    {
        if (self::$carriers !== null) {
            return self::$carriers;
        }

        $carriers = [];
        $handle = fopen(resource_path(self::FILE), 'rb');
        if ($handle === false) {
            return self::$carriers = [];
        }
        try {
            fgetcsv($handle); // heading row
            while (($row = fgetcsv($handle)) !== false) {
                $name = trim((string) ($row[0] ?? ''));
                $code = trim((string) ($row[1] ?? ''));
                if ($code === '' || isset($carriers[mb_strtolower($code)])) {
                    continue;
                }
                $carriers[mb_strtolower($code)] = $name !== '' ? $name : $code;
            }
        } finally {
            fclose($handle);
        }

        return self::$carriers = $carriers;
    }

    /**
     * The stored code of a carrier value from a file (case does not
     * matter), '' for no carrier, or null when it is not a known code.
     */
    public static function normalize(mixed $value): ?string
    {
        $value = mb_strtolower(trim((string) $value));
        if ($value === '') {
            return '';
        }

        return isset(self::all()[$value]) ? $value : null;
    }

    public static function name(?string $code): ?string
    {
        $code = mb_strtolower(trim((string) $code));

        return $code === '' ? null : (self::all()[$code] ?? $code);
    }

    /** @return array<int, array{code: string, name: string}> */
    public static function catalogue(): array
    {
        $list = [];
        foreach (self::all() as $code => $name) {
            $list[] = ['code' => $code, 'name' => $name];
        }

        return $list;
    }
}
