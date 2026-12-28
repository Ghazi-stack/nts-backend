<?php

namespace App\Support;

use App\Services\StoreLocalization;

/**
 * Short calls to StoreLocalization for responses, exports, PDFs and
 * emails. The store is the given one, else the resolved request's store
 * (current_store_id()); without either, the default settings apply.
 *
 * - dateTime(): UTC timestamp -> store timezone, extended date/time format.
 * - date():     UTC timestamp -> store-local date, date format.
 * - calendarDate(): DATE value (never shifted), date format.
 * - local():    UTC timestamp -> store timezone with an explicit format
 *               (short chart labels, time-only columns).
 * - measurement(): stored value + store unit, decimals and separators.
 */
class StoreFormat
{
    public static function dateTime(mixed $value, ?int $storeId = null): ?string
    {
        return self::service()->formatDateTime($value, self::store($storeId));
    }

    /** dateTime() followed by the store's time zone, e.g. "... 10:43 AM EST" (emails). */
    public static function dateTimeWithZone(mixed $value, ?int $storeId = null): ?string
    {
        $formatted = self::dateTime($value, $storeId);
        $zone = $formatted === null ? '' : (string) self::local($value, 'T', $storeId);

        // Zones without an abbreviation give their offset ("+05").
        return $zone === '' ? $formatted : $formatted . ' ' . (preg_match('/^[+-]/', $zone) ? 'UTC' . $zone : $zone);
    }

    public static function date(mixed $value, ?int $storeId = null): ?string
    {
        return self::service()->formatDate($value, self::store($storeId));
    }

    public static function calendarDate(mixed $value, ?int $storeId = null): ?string
    {
        return self::service()->formatCalendarDate($value, self::store($storeId));
    }

    public static function local(mixed $value, string $format, ?int $storeId = null): ?string
    {
        return self::service()->formatLocal($value, $format, self::store($storeId));
    }

    /** @param string $kind 'weight' or 'length' */
    public static function measurement(mixed $value, string $kind, ?int $storeId = null): ?string
    {
        return self::service()->formatMeasurement(is_numeric($value) ? $value : null, $kind, self::store($storeId));
    }

    /** The given store ID when valid, else the current request's store. */
    public static function store(mixed $storeId = null): ?int
    {
        if (is_numeric($storeId) && (int) $storeId > 0) {
            return (int) $storeId;
        }

        return self::service()->currentStoreId();
    }

    private static function service(): StoreLocalization
    {
        return app(StoreLocalization::class);
    }
}
