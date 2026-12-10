<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Localization dropdown options (as in BigCommerce: Settings > Localization)
 * and the mapping between date format identifiers, their PHP date() format
 * strings and the readable examples shown to merchants.
 *
 * Storage (tenant localization_settings.date_timezone JSON):
 *  - date_format / extended_date_time_format: the PHP format actually used
 *    to render dates (unchanged; every existing reader keeps working);
 *  - date_format_id / extended_date_time_format_id: the selected option
 *    (a predefined identifier or "custom");
 *  - custom_date_format / custom_extended_date_time_format: the merchant's
 *    custom PHP formats, kept when a predefined option is selected.
 * Stores saved before identifiers existed are resolved from the PHP format:
 * a predefined one maps to its identifier, anything else reads as custom.
 */
class LocalizationOptions
{
    public const CUSTOM = 'custom';

    /** Reference moment of the examples: 24 July 2020, 3:49 AM. */
    public const EXAMPLE_MOMENT = '2020-07-24 03:49:00';

    public const DATE_FORMAT_MAX = 100;
    public const EXTENDED_FORMAT_MAX = 150;

    /** value => label */
    public const WEIGHT_UNITS = [
        'lbs' => 'Pounds (LBS)',
        'oz' => 'Ounces',
        'kg' => 'Kilograms (KGS)',
        'g' => 'Grams',
        'tonnes' => 'Tonnes',
    ];

    /** BigCommerce offers inches and centimeters only. */
    public const LENGTH_UNITS = [
        'in' => 'Inches',
        'cm' => 'Centimeters',
    ];

    public const DECIMAL_PLACES = [0, 1, 2, 3, 4];

    public const FACTORING_DIMENSIONS = [
        'product_depth' => 'Product depth',
        'product_height' => 'Product height',
        'product_width' => 'Product width',
    ];

    /** Ordered [label, IANA timezone] (DST follows the IANA zone). */
    public const TIMEZONES = [
        ['Midway Island, Samoa (GMT -11:00)', 'Pacific/Midway'],
        ['Hawaii (GMT -10:00)', 'Pacific/Honolulu'],
        ['Alaska (GMT -9:00)', 'America/Anchorage'],
        ['Pacific Time (US & Canada) (GMT -8:00)', 'America/Los_Angeles'],
        ['Mountain Time (US & Canada) (GMT -7:00)', 'America/Denver'],
        ['Central Time (US & Canada), Mexico City (GMT -6:00)', 'America/Chicago'],
        ['Eastern Time (US & Canada), Bogota, Lima (GMT -5:00)', 'America/New_York'],
        ['Atlantic Time (Canada), Caracas, La Paz (GMT -4:00)', 'America/Halifax'],
        ['Newfoundland (GMT -3:30)', 'America/St_Johns'],
        ['Brasília, Buenos Aires, Georgetown (GMT -3:00)', 'America/Sao_Paulo'],
        ['Mid-Atlantic (GMT -2:00)', 'Atlantic/South_Georgia'],
        ['Azores, Cape Verde Islands (GMT -1:00)', 'Atlantic/Azores'],
        ['Western Europe Time, London, Lisbon, Casablanca (GMT)', 'Europe/London'],
        ['Brussels, Copenhagen, Madrid, Paris, Stockholm (GMT +1:00)', 'Europe/Brussels'],
        ['Kaliningrad, South Africa (GMT +2:00)', 'Europe/Kaliningrad'],
        ['Baghdad, Riyadh, Moscow, St. Petersburg (GMT +3:00)', 'Asia/Baghdad'],
        ['Tehran (GMT +3:30)', 'Asia/Tehran'],
        ['Abu Dhabi, Muscat, Baku, Tbilisi (GMT +4:00)', 'Asia/Dubai'],
        ['Kabul (GMT +4:30)', 'Asia/Kabul'],
        ['Ekaterinburg, Islamabad, Karachi, Tashkent (GMT +5:00)', 'Asia/Karachi'],
        ['Bombay, Calcutta, Madras, New Delhi (GMT +5:30)', 'Asia/Kolkata'],
        ['Almaty, Dhaka, Colombo (GMT +6:00)', 'Asia/Dhaka'],
        ['Bangkok, Hanoi, Jakarta (GMT +7:00)', 'Asia/Bangkok'],
        ['Beijing, Perth, Singapore, Hong Kong (GMT +8:00)', 'Asia/Shanghai'],
        ['Tokyo, Seoul, Osaka, Sapporo, Yakutsk (GMT +9:00)', 'Asia/Tokyo'],
        ['Adelaide, Darwin (GMT +9:30)', 'Australia/Adelaide'],
        ['Eastern Australia, Guam, Vladivostok (GMT +10:00)', 'Australia/Sydney'],
        ['Magadan, Solomon Islands, New Caledonia (GMT +11:00)', 'Asia/Magadan'],
        ['Auckland, Wellington, Fiji, Kamchatka (GMT +12:00)', 'Pacific/Auckland'],
    ];

    /** Ordered identifier => PHP date() format (labels are their examples). */
    public const DATE_FORMATS = [
        'day_ordinal_month_year' => 'jS M Y',           // 24th Jul 2020
        'month_day_ordinal_year' => 'M jS Y',           // Jul 24th 2020
        'year_month_day_ordinal' => 'Y M jS',           // 2020 Jul 24th
        'month_day_comma_year' => 'M j, Y',             // Jul 24, 2020
        'month_day_year' => 'M j Y',                    // Jul 24 2020
        'full_month_day_comma_year' => 'F j, Y',        // July 24, 2020
        'mm_dd_yyyy_space' => 'm d Y',                  // 07 24 2020
        'mm_dd_yyyy_slash' => 'm/d/Y',                  // 07/24/2020
        'dd_mm_yy_dot' => 'd.m.y',                      // 24.07.20
        'dd_mm_yy_slash' => 'd/m/y',                    // 24/07/20
        'dd_mm_yyyy_slash' => 'd/m/Y',                  // 24/07/2020
        'dd_mm_yyyy_dot' => 'd.m.Y',                    // 24.07.2020
        'yyyy_mm_dd' => 'Y-m-d',                        // 2020-07-24
    ];

    /** Ordered identifier => PHP date() format (labels are their examples). */
    public const EXTENDED_DATE_TIME_FORMATS = [
        'day_ordinal_month_year_time' => 'jS M Y @ g:i A',         // 24th Jul 2020 @ 3:49 AM
        'month_day_ordinal_year_time' => 'M jS Y @ g:i A',         // Jul 24th 2020 @ 3:49 AM
        'year_month_day_ordinal_time' => 'Y M jS @ g:i A',         // 2020 Jul 24th @ 3:49 AM
        'month_day_comma_year_time' => 'M j, Y @ g:i A',           // Jul 24, 2020 @ 3:49 AM
        'month_day_year_time' => 'M j Y @ g:i A',                  // Jul 24 2020 @ 3:49 AM
        'day_month_year_time' => 'j M Y @ g:i A',                  // 24 Jul 2020 @ 3:49 AM
        'full_month_day_comma_year_time' => 'F j, Y @ g:i A',      // July 24, 2020 @ 3:49 AM
        'mm_dd_yyyy_space_time' => 'm d Y @ g:i A',                // 07 24 2020 @ 3:49 AM
        'mm_dd_yyyy_slash_time' => 'm/d/Y @ g:i A',                // 07/24/2020 @ 3:49 AM
        'dd_mm_yy_dot_time24' => 'd.m.y G:i',                      // 24.07.20 3:49
        'dd_mm_yyyy_dot_time24_padded' => 'd.m.Y H:i',             // 24.07.2020 03:49
        'dd_mm_yyyy_dot_time24' => 'd.m.Y G:i',                    // 24.07.2020 3:49
        'dd_mm_yy_dot_time24_padded' => 'd.m.y H:i',               // 24.07.20 03:49
        'yyyy_mm_dd_time24' => 'Y-m-d G:i',                        // 2020-07-24 3:49
    ];

    /** PHP date() format characters (an unescaped one makes a format). */
    private const FORMAT_CHARACTERS = 'dDjlNSwzWFmMntLoXxYyaABgGhHisuveIOPpTZcrU';

    public static function physicalDimensionOptions(): array
    {
        return [
            'weightMeasurements' => self::pairs(self::WEIGHT_UNITS),
            'lengthMeasurements' => self::pairs(self::LENGTH_UNITS),
            'decimalPlaces' => array_map(fn (int $places) => ['label' => (string) $places, 'value' => $places], self::DECIMAL_PLACES),
            'factoringDimensions' => self::pairs(self::FACTORING_DIMENSIONS),
        ];
    }

    public static function dateTimezoneOptions(): array
    {
        return [
            'timezones' => array_map(fn (array $zone) => ['label' => $zone[0], 'value' => $zone[1]], self::TIMEZONES),
            'dateFormats' => self::formatOptions(self::DATE_FORMATS),
            'extendedDateTimeFormats' => self::formatOptions(self::EXTENDED_DATE_TIME_FORMATS),
        ];
    }

    /** Label of a timezone option, or null when the zone is not listed. */
    public static function timezoneLabel(?string $timezone): ?string
    {
        foreach (self::TIMEZONES as [$label, $zone]) {
            if ($zone === $timezone) {
                return $label;
            }
        }

        return null;
    }

    /**
     * Readable selection of a timezone: the dropdown label when the zone is
     * listed, else the IANA name with its standard GMT offset (the same
     * style as the listed labels). The value is always the IANA zone.
     *
     * @return array{label: ?string, value: ?string, listed: bool}
     */
    public static function timezoneSelection(?string $timezone): array
    {
        $label = self::timezoneLabel($timezone);
        if ($label === null && is_string($timezone) && $timezone !== '') {
            try {
                $zone = new \DateTimeZone($timezone);
                $year = (int) gmdate('Y');
                $standard = min(
                    $zone->getOffset(new \DateTimeImmutable("{$year}-01-01 12:00:00", new \DateTimeZone('UTC'))),
                    $zone->getOffset(new \DateTimeImmutable("{$year}-07-01 12:00:00", new \DateTimeZone('UTC')))
                );
                $offset = $standard === 0 ? '' : sprintf(' %s%d:%02d', $standard < 0 ? '-' : '+', intdiv(abs($standard), 3600), intdiv(abs($standard) % 3600, 60));
                $label = "{$timezone} (GMT{$offset})";
            } catch (\Throwable) {
                $label = null;
            }
        }

        return ['label' => $label, 'value' => $timezone, 'listed' => self::timezoneLabel($timezone) !== null];
    }

    /**
     * Readable selections of stored physical dimensions (dropdown fields).
     * An unknown stored value keeps its value with a null label.
     *
     * @return array<string, array{label: ?string, value: mixed}>
     */
    public static function physicalSelections(array $physical): array
    {
        $pick = fn (array $options, $value) => [
            'label' => is_string($value) || is_int($value) ? ($options[$value] ?? null) : null,
            'value' => $value,
        ];
        $places = $physical['decimal_places'] ?? null;
        $places = is_numeric($places) ? (int) $places : $places;

        return [
            'weightUnitSelection' => $pick(self::WEIGHT_UNITS, $physical['weight_unit'] ?? null),
            'lengthUnitSelection' => $pick(self::LENGTH_UNITS, $physical['length_unit'] ?? null),
            'decimalPlacesSelection' => [
                'label' => is_int($places) && in_array($places, self::DECIMAL_PLACES, true) ? (string) $places : null,
                'value' => $places,
            ],
            'factoringDimensionSelection' => $pick(self::FACTORING_DIMENSIONS, $physical['factoring_dimension'] ?? null),
        ];
    }

    /**
     * The machine value of a dropdown input that was sent as its label
     * (e.g. "Pounds (LBS)" => "lbs"); any other input is returned as is.
     *
     * @param string $group weight, length, factoring, timezone, date or extended
     */
    public static function valueForLabel(string $group, mixed $input): mixed
    {
        if (!is_string($input) || $input === '') {
            return $input;
        }

        $options = match ($group) {
            'weight' => self::WEIGHT_UNITS,
            'length' => self::LENGTH_UNITS,
            'factoring' => self::FACTORING_DIMENSIONS,
            'timezone' => array_column(self::TIMEZONES, 0, 1),
            'date', 'extended' => array_map(fn (string $format) => self::example($format), self::catalog($group)) + [self::CUSTOM => 'Custom format'],
            default => [],
        };
        if (array_key_exists($input, $options)) {
            return $input;
        }
        $value = array_search($input, $options, true);

        return $value === false ? $input : $value;
    }

    /** The example of a PHP format at the reference moment (UTC). */
    public static function example(string $format): string
    {
        return Carbon::parse(self::EXAMPLE_MOMENT, 'UTC')->format($format);
    }

    /** @return array<string, string> identifier => PHP format */
    public static function catalog(string $kind): array
    {
        return $kind === 'extended' ? self::EXTENDED_DATE_TIME_FORMATS : self::DATE_FORMATS;
    }

    /**
     * The selected option of a stored date_timezone category.
     *
     * @param string $kind 'date' or 'extended'
     * @return array{type: string, id: string, format: string, displayValue: string, customFormat: ?string, label: string}
     */
    public static function selection(string $kind, array $dateTimezone): array
    {
        [$formatKey, $idKey, $customKey] = self::keys($kind);
        $catalog = self::catalog($kind);
        $format = (string) ($dateTimezone[$formatKey] ?? '');
        $storedId = $dateTimezone[$idKey] ?? null;
        $custom = is_string($dateTimezone[$customKey] ?? null) && $dateTimezone[$customKey] !== ''
            ? $dateTimezone[$customKey]
            : null;

        if (is_string($storedId) && isset($catalog[$storedId]) && $catalog[$storedId] === $format) {
            $id = $storedId;
        } elseif ($storedId === self::CUSTOM && $format !== '' && ($custom === null || $custom === $format)) {
            $id = self::CUSTOM;
        } else {
            // Saved before identifiers existed, or the format was changed
            // without them (country standard presets): from the PHP format.
            $id = array_search($format, $catalog, true) ?: self::CUSTOM;
            if ($id === self::CUSTOM) {
                // The custom input shows the format actually in use.
                $custom = $format;
            }
        }

        if ($id === self::CUSTOM) {
            $custom ??= $format;
        }

        return [
            'type' => $id === self::CUSTOM ? 'custom' : 'predefined',
            'id' => $id,
            'format' => $format,
            'displayValue' => $format === '' ? '' : self::example($format),
            'customFormat' => $custom,
            // The selected dropdown option's label.
            'label' => $id === self::CUSTOM ? 'Custom format' : self::example($catalog[$id]),
        ];
    }

    /**
     * Resolve a saved selection: the option chosen (identifier, "custom",
     * or - for older clients - a PHP format string) and the optional custom
     * format input. The stored custom format is kept unless a new one is
     * given; a custom selection needs a valid custom format.
     *
     * @return array{format: string, id: string, customFormat: ?string, error: ?array{field: string, message: string}}
     */
    public static function resolveInput(string $kind, string $selected, ?string $customInput, array $stored): array
    {
        [, , $customKey] = self::keys($kind);
        $catalog = self::catalog($kind);
        $customField = $kind === 'extended' ? 'customExtendedDateTimeFormat' : 'customDateFormat';
        $selectField = $kind === 'extended' ? 'extendedDateTimeFormat' : 'dateFormat';
        $max = $kind === 'extended' ? self::EXTENDED_FORMAT_MAX : self::DATE_FORMAT_MAX;
        $storedCustom = is_string($stored[$customKey] ?? null) && $stored[$customKey] !== '' ? $stored[$customKey] : null;
        $fail = fn (string $field, string $message) => ['format' => '', 'id' => '', 'customFormat' => null, 'error' => compact('field', 'message')];

        $customInput = $customInput !== null && trim($customInput) !== '' ? $customInput : null;
        if ($customInput !== null && ($error = self::customFormatError($customInput, $max)) !== null) {
            return $fail($customField, $error);
        }
        // A display label is not a format (it would render the wrong date).
        if ($customInput !== null && self::isOptionLabel($kind, $customInput)) {
            return $fail($customField, 'Send a PHP date format (for example d/m/Y), not a display label.');
        }
        // A dropdown label sent instead of its value selects that option.
        $selected = (string) self::valueForLabel($kind, $selected);
        $custom = $customInput ?? $storedCustom;

        if (isset($catalog[$selected])) {
            return ['format' => $catalog[$selected], 'id' => $selected, 'customFormat' => $custom, 'error' => null];
        }

        if ($selected === self::CUSTOM) {
            if ($custom === null) {
                return $fail($customField, 'A custom format is required when Custom format is selected.');
            }

            return ['format' => $custom, 'id' => self::CUSTOM, 'customFormat' => $custom, 'error' => null];
        }

        // Older clients send the PHP format itself.
        $id = array_search($selected, $catalog, true);
        if ($id !== false) {
            return ['format' => $selected, 'id' => $id, 'customFormat' => $custom, 'error' => null];
        }
        if (($error = self::customFormatError($selected, $max)) !== null) {
            return $fail($selectField, 'Select a listed format or Custom format. ' . $error);
        }

        return ['format' => $selected, 'id' => self::CUSTOM, 'customFormat' => $customInput ?? $selected, 'error' => null];
    }

    /** Whether text is one of a format dropdown's labels (examples or "Custom format"). */
    private static function isOptionLabel(string $kind, string $text): bool
    {
        return self::valueForLabel($kind, $text) !== $text;
    }

    /** Why a custom PHP date format is invalid, or null when it is valid. */
    public static function customFormatError(string $format, int $max): ?string
    {
        if (trim($format) === '') {
            return 'The custom format must not be empty.';
        }
        if (mb_strlen($format) > $max) {
            return "The custom format may not be longer than {$max} characters.";
        }
        if (preg_match('/[\x00-\x1F\x7F<>]/u', $format) || !mb_check_encoding($format, 'UTF-8')) {
            return 'The custom format contains characters that are not allowed.';
        }

        $hasToken = false;
        $length = strlen($format);
        for ($i = 0; $i < $length; $i++) {
            if ($format[$i] === '\\') {
                $i++; // escaped literal

                continue;
            }
            if (str_contains(self::FORMAT_CHARACTERS, $format[$i])) {
                $hasToken = true;
            }
        }
        if (!$hasToken) {
            return 'The custom format must contain at least one PHP date format character (for example d, m, Y, H or i).';
        }

        try {
            if (trim(self::example($format)) === '') {
                return 'The custom format produces an empty date.';
            }
        } catch (\Throwable) {
            return 'The custom format is not a valid PHP date format.';
        }

        return null;
    }

    /** @return array{0: string, 1: string, 2: string} format, identifier and custom storage keys */
    public static function keys(string $kind): array
    {
        return $kind === 'extended'
            ? ['extended_date_time_format', 'extended_date_time_format_id', 'custom_extended_date_time_format']
            : ['date_format', 'date_format_id', 'custom_date_format'];
    }

    private static function pairs(array $options): array
    {
        $result = [];
        foreach ($options as $value => $label) {
            $result[] = ['label' => $label, 'value' => $value];
        }

        return $result;
    }

    private static function formatOptions(array $catalog): array
    {
        $options = [];
        foreach ($catalog as $id => $format) {
            $options[] = ['label' => self::example($format), 'value' => $id];
        }
        $options[] = ['label' => 'Custom format', 'value' => self::CUSTOM];

        return $options;
    }
}
