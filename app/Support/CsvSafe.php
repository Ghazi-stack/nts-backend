<?php

namespace App\Support;

/**
 * Spreadsheet formula protection for CSV exports. Excel and Google Sheets run
 * a cell that starts with =, +, -, @, a tab or a line break as a formula, so
 * such text gets a leading apostrophe ("'=1+1") and is shown as typed. Numbers
 * ("-5.00") are left alone. import() takes the apostrophe off again, so an
 * exported file can be imported without changing the data.
 */
class CsvSafe
{
    private const TRIGGERS = "=+-@\t\r\n";

    /** @param array<int|string, mixed> $row */
    public static function row(array $row): array
    {
        return array_map(self::cell(...), $row);
    }

    public static function cell(mixed $value): mixed
    {
        return is_string($value) && self::startsFormula($value) ? "'" . $value : $value;
    }

    public static function import(string $value): string
    {
        return str_starts_with($value, "'") && self::startsFormula(substr($value, 1)) ? substr($value, 1) : $value;
    }

    private static function startsFormula(string $value): bool
    {
        return $value !== '' && strpbrk($value[0], self::TRIGGERS) !== false && !is_numeric($value);
    }
}
