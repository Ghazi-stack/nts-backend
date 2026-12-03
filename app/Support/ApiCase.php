<?php

namespace App\Support;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Str;

/**
 * Converts between the camelCase API contract and snake_case data.
 *
 * Database columns stay snake_case. Controllers validate camelCase request
 * keys, map them to columns with an explicit camelCase => column list, and
 * convert response keys to camelCase.
 *
 * Only lowercase snake_case keys are converted (e.g. `zone_type` →
 * `zoneType`, `address_line_1` → `addressLine1`). Other keys, such as
 * FedEx codes (`FEDEX_GROUND`), numeric indexes and keys that are already
 * camelCase, are kept as they are. Values are never changed.
 */
final class ApiCase
{
    private const SNAKE_KEY = '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/';

    /**
     * Response data with every snake_case key converted to camelCase, at any
     * depth. Models and collections are serialized with toArray() first.
     *
     * @param array<string, string> $renames snake_case key => camelCase key, for
     *                                       keys whose API name differs from the
     *                                       plain conversion (applied at any depth)
     */
    public static function toCamel(mixed $data, array $renames = []): mixed
    {
        if ($data instanceof Arrayable) {
            $data = $data->toArray();
        }
        if (!is_array($data)) {
            return $data;
        }

        $result = [];
        foreach ($data as $key => $value) {
            $apiKey = is_string($key) ? ($renames[$key] ?? self::camelKey($key)) : $key;
            $result[$apiKey] = self::toCamel($value, $renames);
        }

        return $result;
    }

    /**
     * Request input with legacy snake_case keys moved to their camelCase
     * names, at any depth, so validation sees the camelCase contract. When a
     * client sends both forms of a key, the camelCase value wins.
     */
    public static function camelInput(array $input): array
    {
        $result = [];

        // camelCase (and non-snake) keys first, so they take precedence.
        foreach ($input as $key => $value) {
            if (!is_string($key) || !preg_match(self::SNAKE_KEY, $key)) {
                $result[$key] = is_array($value) ? self::camelInput($value) : $value;
            }
        }
        foreach ($input as $key => $value) {
            if (is_string($key) && preg_match(self::SNAKE_KEY, $key)) {
                $apiKey = Str::camel($key);
                if (!array_key_exists($apiKey, $result)) {
                    $result[$apiKey] = is_array($value) ? self::camelInput($value) : $value;
                }
            }
        }

        return $result;
    }

    /**
     * Validated camelCase data mapped to database columns. Only keys listed in
     * $map are returned, and only when they were sent.
     *
     * @param array<string, string> $map camelCase API key => database column
     */
    public static function toColumns(array $data, array $map): array
    {
        $columns = [];
        foreach ($map as $apiKey => $column) {
            if (array_key_exists($apiKey, $data)) {
                $columns[$column] = $data[$apiKey];
            }
        }

        return $columns;
    }

    public static function camelKey(string $key): string
    {
        return preg_match(self::SNAKE_KEY, $key) ? Str::camel($key) : $key;
    }
}
