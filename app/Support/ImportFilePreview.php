<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use RuntimeException;

/**
 * The columns of an import file for the field-mapping step: headings and a
 * sample value from the first data row. Only the first sheet's first two
 * rows are loaded, so large files stay cheap.
 */
final class ImportFilePreview
{
    /**
     * @param  array{delimiter?: string, enclosure?: string}  $csvSettings
     * @return array<int, array{index: int, header: string, sample: string}>
     */
    public static function columns(string $path, string $extension, bool $hasHeaders, array $csvSettings = []): array
    {
        $type = config('excel.extension_detector', [])[strtolower($extension)] ?? null;
        $reader = IOFactory::createReader($type ?: IOFactory::identify($path));

        if ($reader instanceof Csv) {
            $reader->setDelimiter($csvSettings['delimiter'] ?? ',');
            $reader->setEnclosure($csvSettings['enclosure'] ?? '"');
            $reader->setInputEncoding(Csv::GUESS_ENCODING);
        }
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }

        // A CSV file is one sheet; workbooks load only their first sheet.
        if (!$reader instanceof Csv && method_exists($reader, 'listWorksheetNames')) {
            $sheets = $reader->listWorksheetNames($path);
            if ($sheets === []) {
                throw new RuntimeException('The file has no worksheet.');
            }
            $reader->setLoadSheetsOnly([$sheets[0]]);
        }
        $reader->setReadFilter(new class implements IReadFilter {
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= 2;
            }
        });

        $spreadsheet = $reader->load($path);
        try {
            $rows = $spreadsheet->getActiveSheet()->rangeToArray(
                'A1:' . $spreadsheet->getActiveSheet()->getHighestColumn() . '2',
                null,
                false,
                false
            );
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        $first = $rows[0] ?? [];
        $sample = $hasHeaders ? ($rows[1] ?? []) : $first;
        $width = max(count($first), count($sample));
        // Trailing columns with neither heading nor sample are not columns.
        while ($width > 0 && self::text($first[$width - 1] ?? null) === '' && self::text($sample[$width - 1] ?? null) === '') {
            $width--;
        }

        $columns = [];
        for ($index = 0; $index < $width; $index++) {
            $header = $hasHeaders ? self::text($first[$index] ?? null) : '';
            $columns[] = [
                'index'  => $index,
                'header' => $header !== '' ? $header : 'Column ' . ($index + 1),
                'sample' => mb_substr(self::text($sample[$index] ?? null), 0, 200),
            ];
        }

        return $columns;
    }

    private static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        return trim((string) $value);
    }
}
