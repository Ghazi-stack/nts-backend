<?php

namespace App\Services;

use App\Models\LocalizationSetting;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeInterface;
use DateTimeZone;

/**
 * Presentation of a store's localization settings: store-local dates and
 * times in the selected (or custom) formats, and measurements with the
 * store's units, decimal places and separators.
 *
 * Timestamps are stored in UTC and converted only here, for display. With
 * daylight saving enabled the IANA zone's own rules apply; with it disabled
 * the zone's standard (non-DST) offset is used all year, as in BigCommerce.
 * Date-only values (DATE columns) are calendar dates and are never shifted.
 *
 * Settings are read once per store per request/job (bound as a scoped
 * instance) and dropped by forget() when the store saves new settings.
 */
class StoreLocalization
{
    /** @var array<int|string, array> */
    private array $settings = [];

    /** @return array{country: array, physical_dimensions: array, date_timezone: array} */
    public function settings(?int $storeId): array
    {
        $key = $storeId ?? 'default';

        return $this->settings[$key] ??= LocalizationSetting::forStore($storeId);
    }

    /** The resolved request's store ID (legacy_store_id), or null. */
    public function currentStoreId(): ?int
    {
        try {
            $storeId = current_store_id();
        } catch (\Throwable) {
            return null;
        }

        return is_numeric($storeId) && (int) $storeId > 0 ? (int) $storeId : null;
    }

    public function forget(?int $storeId = null): void
    {
        if ($storeId === null) {
            $this->settings = [];

            return;
        }
        unset($this->settings[$storeId]);
    }

    /** The zone dates are shown in (a fixed standard offset when DST is disabled). */
    public function timezone(?int $storeId): DateTimeZone
    {
        $dateTimezone = $this->settings($storeId)['date_timezone'];
        try {
            $zone = new DateTimeZone((string) ($dateTimezone['timezone'] ?? 'UTC'));
        } catch (\Throwable) {
            $zone = new DateTimeZone('UTC');
        }

        $dstEnabled = filter_var($dateTimezone['dst_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        if ($dstEnabled) {
            return $zone;
        }

        $year = (int) gmdate('Y');
        $january = $zone->getOffset(new \DateTimeImmutable("{$year}-01-01 12:00:00", new DateTimeZone('UTC')));
        $july = $zone->getOffset(new \DateTimeImmutable("{$year}-07-01 12:00:00", new DateTimeZone('UTC')));
        if ($january === $july) {
            return $zone;
        }

        $standard = min($january, $july);

        return new DateTimeZone(sprintf('%s%02d:%02d', $standard < 0 ? '-' : '+', intdiv(abs($standard), 3600), intdiv(abs($standard) % 3600, 60)));
    }

    /** The store's date format (PHP), as stored. */
    public function dateFormat(?int $storeId): string
    {
        $format = $this->settings($storeId)['date_timezone']['date_format'] ?? null;

        return is_string($format) && $format !== '' ? $format : 'Y-m-d';
    }

    /** The store's extended date and time format (PHP), as stored. */
    public function dateTimeFormat(?int $storeId): string
    {
        $format = $this->settings($storeId)['date_timezone']['extended_date_time_format'] ?? null;

        return is_string($format) && $format !== '' ? $format : 'Y-m-d H:i';
    }

    /** A UTC timestamp in store-local time, extended date and time format. */
    public function formatDateTime(mixed $value, ?int $storeId): ?string
    {
        $moment = $this->moment($value);

        return $moment?->setTimezone($this->timezone($storeId))->format($this->dateTimeFormat($storeId));
    }

    /** A UTC timestamp's store-local date, date format. */
    public function formatDate(mixed $value, ?int $storeId): ?string
    {
        $moment = $this->moment($value);

        return $moment?->setTimezone($this->timezone($storeId))->format($this->dateFormat($storeId));
    }

    /** A calendar date (DATE column) in the date format, never shifted. */
    public function formatCalendarDate(mixed $value, ?int $storeId): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $day = $value instanceof DateTimeInterface
                ? $value->format('Y-m-d')
                : substr(trim((string) $value), 0, 10);
            $date = Carbon::createFromFormat('!Y-m-d', $day, 'UTC');
        } catch (\Throwable) {
            return null;
        }

        return $date ? $date->format($this->dateFormat($storeId)) : null;
    }

    /**
     * The current moment in the store's display zone. Use it for
     * store-local periods (today, this week/month/year), then convert the
     * boundaries with utc() before querying UTC columns.
     */
    public function now(?int $storeId): Carbon
    {
        return Carbon::now('UTC')->setTimezone($this->timezone($storeId));
    }

    /** UTC copies of store-local boundaries, ready for UTC column queries. */
    public function utcRange(CarbonInterface $from, CarbonInterface $to): array
    {
        return [Carbon::instance($from)->utc(), Carbon::instance($to)->utc()];
    }

    /**
     * UTC [start, end] of a store-local calendar day ('Y-m-d' or a date).
     * Null for an unreadable day.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public function dayRangeUtc(mixed $day, ?int $storeId): ?array
    {
        $local = $this->localDay($day, $storeId);

        return $local ? $this->utcRange($local->copy()->startOfDay(), $local->copy()->endOfDay()) : null;
    }

    /**
     * UTC range from the start of one store-local day to the end of
     * another (custom date-range filters). Null when either is unreadable.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public function daysRangeUtc(mixed $fromDay, mixed $toDay, ?int $storeId): ?array
    {
        $from = $this->localDay($fromDay, $storeId);
        $to = $this->localDay($toDay, $storeId);

        return $from && $to ? $this->utcRange($from->startOfDay(), $to->endOfDay()) : null;
    }

    /** Today's store-local calendar date, 'Y-m-d'. */
    public function today(?int $storeId): string
    {
        return $this->now($storeId)->format('Y-m-d');
    }

    /** The store-local calendar date ('Y-m-d') of a UTC timestamp. */
    public function localDateString(mixed $value, ?int $storeId): ?string
    {
        $moment = $this->moment($value);

        return $moment?->setTimezone($this->timezone($storeId))->format('Y-m-d');
    }

    /** A UTC timestamp as store-local 'Y-m-d H:i:s' (for date/time inputs). */
    public function toLocalInput(mixed $value, ?int $storeId): ?string
    {
        $moment = $this->moment($value);

        return $moment?->setTimezone($this->timezone($storeId))->format('Y-m-d H:i:s');
    }

    /** A UTC timestamp in store-local time with an explicit PHP format (chart labels and similar). */
    public function formatLocal(mixed $value, string $format, ?int $storeId): ?string
    {
        $moment = $this->moment($value);

        return $moment?->setTimezone($this->timezone($storeId))->format($format);
    }

    /**
     * A store-local date/time input as UTC (for storing scheduled events).
     * A value without an offset is store-local time; a value with an
     * explicit offset or "Z" keeps its own. Null when unreadable.
     */
    public function parseLocalInput(mixed $value, ?int $storeId): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value, $this->timezone($storeId))->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    private function localDay(mixed $day, ?int $storeId): ?Carbon
    {
        try {
            $text = $day instanceof DateTimeInterface ? $day->format('Y-m-d') : substr(trim((string) $day), 0, 10);
            $date = Carbon::createFromFormat('!Y-m-d', $text, $this->timezone($storeId));

            return $date ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Measurements of a product dimensions array for API responses: the
     * store's units and each value formatted for display (raw values are
     * returned separately and never converted).
     *
     * @return array{measurementUnits: array, dimensionsFormatted: array}
     */
    public function measurementPayload(array $dimensions, ?int $storeId): array
    {
        return [
            'measurementUnits' => $this->units($storeId),
            'dimensionsFormatted' => [
                'weight' => $this->formatMeasurement($dimensions['weight'] ?? null, 'weight', $storeId),
                'width' => $this->formatMeasurement($dimensions['width'] ?? null, 'length', $storeId),
                'height' => $this->formatMeasurement($dimensions['height'] ?? null, 'length', $storeId),
                'depth' => $this->formatMeasurement($dimensions['depth'] ?? null, 'length', $storeId),
            ],
        ];
    }

    /** @return array{weightUnit: string, lengthUnit: string} */
    public function units(?int $storeId): array
    {
        $dimensions = $this->settings($storeId)['physical_dimensions'];

        return [
            'weightUnit' => (string) ($dimensions['weight_unit'] ?? 'lbs'),
            'lengthUnit' => (string) ($dimensions['length_unit'] ?? 'cm'),
        ];
    }

    /** A number with the store's decimal places and separators. */
    public function formatNumber(float|int|string|null $value, ?int $storeId): ?string
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $dimensions = $this->settings($storeId)['physical_dimensions'];
        $places = (int) ($dimensions['decimal_places'] ?? 2);

        return number_format(
            (float) $value,
            max(0, min(4, $places)),
            (string) ($dimensions['decimal_token'] ?? '.'),
            (string) ($dimensions['thousands_token'] ?? ',')
        );
    }

    /**
     * A stored measurement (already in the store's unit; never converted)
     * formatted with its unit, e.g. "1,250.50 kg".
     *
     * @param string $kind 'weight' or 'length'
     */
    public function formatMeasurement(float|int|string|null $value, string $kind, ?int $storeId): ?string
    {
        $number = $this->formatNumber($value, $storeId);
        if ($number === null) {
            return null;
        }
        $units = $this->units($storeId);

        return $number . ' ' . ($kind === 'weight' ? $units['weightUnit'] : $units['lengthUnit']);
    }

    private function moment(mixed $value): ?CarbonInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return $value instanceof DateTimeInterface
                ? Carbon::instance($value)
                : Carbon::parse((string) $value, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }
}
