<?php

namespace App\Support;

use DOMElement;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Filters\ChunkReadFilter;
use Maatwebsite\Excel\Imports\HeadingRowExtractor;
use Maatwebsite\Excel\Imports\HeadingRowFormatter;
use Maatwebsite\Excel\Row;
use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as SharedDate;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use RuntimeException;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * Counts the rows a spreadsheet import will process, without loading the
 * workbook (IC-01: IOFactory::load() of a 20,003 x 55 .xlsx needed over
 * 1.8 GB just to count rows).
 *
 * "Rows the import processes" follows Laravel Excel exactly, for an import
 * with WithHeadingRow + SkipsEmptyRows and without WithMultipleSheets
 * (ProductImport):
 * - Every worksheet is imported, each with its own heading row.
 * - A row is empty when array_filter() of its values drops them all: null,
 *   '', '0', 0, 0.0 and false are empty; ' ' is not
 *   (Maatwebsite\Excel\Row::isEmpty()).
 * - Values are typed the way the readers type them: the CSV reader turns
 *   "true"/"false" into booleans and numeric strings into numbers ("0",
 *   "0.0" and "-0" become 0; "00" and " 0" stay strings); the XLSX reader
 *   reads shared strings, inline strings, booleans, numbers and formulas
 *   (a formula is its "=..." text, so it is never empty).
 * - Values are keyed by the formatted heading, so when two columns have the
 *   same heading key only the last of them counts (Row::toArray()).
 *
 * Memory stays flat: .xlsx is streamed with XMLReader from the zip, .csv is
 * read line by line; nothing keeps cells. Other formats (.xls, .ods...) are
 * read in row slices with Laravel Excel's own chunk filter, so only one
 * slice is in memory at a time.
 */
final class ImportRowCounter
{
    /** Rows per slice for formats that cannot be streamed (.xls, .ods...). */
    private const SLICE_ROWS = 500;

    /** Stands in for a non-empty shared string in data rows. */
    private const FILLED = 'x';

    public static function count(string $path, string $extension, int $headingRow = 1): int
    {
        return self::inspect($path, $extension, $headingRow)['rows'];
    }

    /**
     * Rows the import will process, and the widest data column.
     *
     * @param  array  $csvSettings  Laravel Excel CSV settings that override
     *                              config('excel.imports.csv') (as WithCustomCsvSettings does).
     * @return array{rows: int, columns: int}
     */
    public static function inspect(string $path, string $extension, int $headingRow = 1, array $csvSettings = []): array
    {
        return match (self::readerType($path, $extension)) {
            Excel::XLSX => self::inspectXlsx($path, $headingRow),
            Excel::CSV  => self::inspectCsv($path, $headingRow, $csvSettings),
            default     => self::inspectWithReader($path, self::readerType($path, $extension), $headingRow),
        };
    }

    /**
     * inspect() for a limits check in front of an import that reads the
     * file itself: null when the file cannot be inspected, so the import
     * runs and reports the file as it always has.
     */
    public static function inspectOrNull(string $path, string $extension, int $headingRow = 1, array $csvSettings = []): ?array
    {
        try {
            return self::inspect($path, $extension, $headingRow, $csvSettings);
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Import file could not be inspected before import', [
                'extension' => $extension,
                'error'     => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** The reader Laravel Excel picks: by extension, else by content. */
    private static function readerType(string $path, string $extension): string
    {
        $detected = config('excel.extension_detector', [])[strtolower($extension)] ?? null;

        return $detected ?: IOFactory::identify($path);
    }

    // ------------------------------------------------------------------
    // .xlsx
    // ------------------------------------------------------------------

    private static function inspectXlsx(string $path, int $headingRow): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Unable to open the spreadsheet.');
        }

        try {
            $parts = XlsxPackage::parts($zip);
            $sheetEntries = array_column($parts["sheets"], "entry");
            $sharedStringsEntry = $parts["sharedStrings"];
        } finally {
            $zip->close();
        }

        // Pass 1: each sheet's heading row, and the shared strings it uses.
        $headingCells = [];
        $neededStrings = [];
        foreach ($sheetEntries as $index => $entry) {
            $headingCells[$index] = self::readXlsxHeadingCells($path, $entry, $headingRow, $neededStrings);
        }

        // Pass 2: which shared strings are empty ('' or '0'), and the text
        // of the ones used in heading rows.
        $sharedStrings = $sharedStringsEntry !== null
            ? self::scanSharedStrings($path, $sharedStringsEntry, $neededStrings)
            : ['count' => 0, 'blank' => [], 'text' => []];

        // Pass 3: count rows.
        $rows = 0;
        $columns = 0;
        foreach ($sheetEntries as $index => $entry) {
            $headingValues = [];
            foreach ($headingCells[$index] as $column => $cell) {
                $headingValues[$column] = self::xlsxValue($cell, $sharedStrings, true);
            }
            $keys = self::headingKeys($headingValues);

            [$sheetRows, $sheetColumns] = self::countXlsxSheet($path, $entry, $headingRow, $sharedStrings, $keys);
            $rows += $sheetRows;
            $columns = max($columns, $sheetColumns);
        }

        return ['rows' => $rows, 'columns' => $columns];
    }

    /**
     * Cells of the heading row, by 0-based column.
     *
     * @param  array<int, true>  $neededStrings  shared string indexes used (filled in)
     * @return array<int, array>
     */
    private static function readXlsxHeadingCells(string $path, string $entry, int $headingRow, array &$neededStrings): array
    {
        if ($headingRow < 1) {
            return [];
        }

        $xml = XlsxPackage::open($path, $entry);
        $cells = [];

        try {
            $rowOrdinal = 0;
            $rowNumber = 0;
            $position = 0;
            while ($xml->read()) {
                if ($xml->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($xml->localName === 'row') {
                    $rowOrdinal++;
                    $rowNumber = (int) ($xml->getAttribute('r') ?? $rowOrdinal);
                    $position = 0;
                    if ($rowNumber > $headingRow) {
                        break;
                    }
                } elseif ($xml->localName === 'c') {
                    $position++;
                    $column = self::cellColumn($xml->getAttribute('r'), $position);
                    $cell = self::readXlsxCell($xml);
                    if ($rowNumber === $headingRow) {
                        $cells[$column] = $cell;
                        if ($cell['t'] === 's' && $cell['v'] !== null && $cell['v'] !== '') {
                            $neededStrings[(int) $cell['v']] = true;
                        }
                    }
                }
            }
        } finally {
            $xml->close();
        }

        // Every column up to the last heading cell is a heading (null when blank).
        if ($cells !== []) {
            $cells += array_fill(0, max(array_keys($cells)) + 1, null);
            ksort($cells);
        }

        return $cells;
    }

    /**
     * @return array{0: int, 1: int} rows the import processes, widest data column
     */
    private static function countXlsxSheet(string $path, string $entry, int $headingRow, array $sharedStrings, array $keys): array
    {
        $xml = XlsxPackage::open($path, $entry);
        $count = 0;
        $columns = 0;

        try {
            $rowOrdinal = 0;
            $rowNumber = 0;
            $position = 0;
            $rowHasData = false;
            // next() already moves to the following node: do not read() past it.
            $advance = true;
            while (!$advance || $xml->read()) {
                $advance = true;
                if ($xml->nodeType === XMLReader::END_ELEMENT) {
                    if ($xml->localName === 'row') {
                        if ($rowHasData && $rowNumber > $headingRow) {
                            $count++;
                        }
                        $rowHasData = false;
                    }
                    continue;
                }
                if ($xml->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }

                if ($xml->localName === 'row') {
                    $rowOrdinal++;
                    $rowNumber = (int) ($xml->getAttribute('r') ?? $rowOrdinal);
                    $position = 0;
                    $rowHasData = false;
                    // A self-closing <row/> has no cells and no end tag.
                } elseif ($xml->localName === 'c') {
                    $position++;
                    $column = self::cellColumn($xml->getAttribute('r'), $position);
                    // A cell without children has no value, except an error
                    // cell, which the reader fills with #NULL!.
                    if ($xml->isEmptyElement && $xml->getAttribute('t') !== 'e') {
                        continue;
                    }
                    $columns = max($columns, $column + 1);

                    // Once the row has data, the rest of its cells only
                    // matter for the column count.
                    if ($rowHasData || $rowNumber <= $headingRow) {
                        if (!$xml->next()) {
                            break;
                        }
                        $advance = false;
                        continue;
                    }

                    // A value counts only in the column that wins its key,
                    // and stays counted: a later empty cell cannot clear it.
                    $value = self::xlsxValue(self::readXlsxCell($xml), $sharedStrings, false);
                    if ($value && self::isEffectiveColumn($keys, $column)) {
                        $rowHasData = true;
                    }
                }
            }
        } finally {
            $xml->close();
        }

        return [$count, $columns];
    }

    /** 0-based column from a cell reference, or from its position in the row. */
    private static function cellColumn(?string $reference, int $position): int
    {
        if ($reference !== null && $reference !== '' && preg_match('/^\$?([A-Za-z]{1,3})/', $reference, $match)) {
            return Coordinate::columnIndexFromString(strtoupper($match[1])) - 1;
        }

        return $position - 1;
    }

    /**
     * Reads the current <c> element and its children (<f>, <v>, <is>).
     * Leaves the reader on the cell's end tag.
     */
    private static function readXlsxCell(XMLReader $xml): array
    {
        $cell = ['t' => (string) ($xml->getAttribute('t') ?? ''), 'f' => false, 'fUsable' => false, 'fText' => '', 'v' => null, 'is' => null];
        if ($xml->isEmptyElement) {
            return $cell;
        }

        $depth = $xml->depth;
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                break;
            }
            if ($xml->nodeType !== XMLReader::ELEMENT || $xml->depth !== $depth + 1) {
                continue;
            }

            switch ($xml->localName) {
                case 'f':
                    $shared = strtolower((string) $xml->getAttribute('t')) === 'shared';
                    $cell['f'] = true;
                    $cell['fText'] = $xml->isEmptyElement ? '' : $xml->readString();
                    $cell['fUsable'] = $cell['fText'] !== '' || $shared;
                    break;
                case 'v':
                    $cell['v'] = $xml->isEmptyElement ? '' : $xml->readString();
                    break;
                case 'is':
                    // Its children are deeper than depth + 1, so the loop
                    // reads past them without matching.
                    $node = $xml->expand();
                    $cell['is'] = $node instanceof DOMElement ? self::richText($node) : '';
                    break;
            }
        }

        return $cell;
    }

    /**
     * The cell's value as Laravel Excel reads it (read_only, no formula
     * calculation). Data rows replace non-empty shared strings with a
     * placeholder; heading rows get the text.
     */
    private static function xlsxValue(?array $cell, array $sharedStrings, bool $withText): mixed
    {
        if ($cell === null) {
            return null;
        }

        $formula = '=' . $cell['fText'];

        switch ($cell['t']) {
            case 's':
                // A shared string cell never reads its formula.
                if ((string) $cell['v'] === '') {
                    return '';
                }
                $index = (int) $cell['v'];
                if ($index >= $sharedStrings['count']) {
                    return null;
                }
                if (isset($sharedStrings['blank'][$index])) {
                    return $sharedStrings['blank'][$index];
                }

                return $withText ? ($sharedStrings['text'][$index] ?? self::FILLED) : self::FILLED;

            case 'b':
                if ($cell['f']) {
                    return $formula;
                }
                if ($cell['v'] === null) {
                    return null;
                }

                return $cell['v'] == '0' ? false : ($cell['v'] == '1' ? true : (bool) $cell['v']);

            case 'str':
                if ($cell['fUsable']) {
                    return $formula;
                }

                return $cell['v'] === null ? null : (string) $cell['v'];

            case 'inlineStr':
                return $cell['f'] ? $formula : (string) $cell['is'];

            case 'e':
                // Error cells always hold an error code (#NULL! when unknown).
                return $cell['f'] ? $formula : ($cell['v'] ?? '#NULL!');

            default:
                if ($cell['f']) {
                    return $formula;
                }
                $value = $cell['v'];

                if ($cell['t'] === '') {
                    return self::boundValue($value);
                }
                if ($value === null || $value === '') {
                    return null;
                }
                if ($cell['t'] === 'n') {
                    return is_numeric($value) ? 0 + $value : $value;
                }
                if ($cell['t'] === 'd') {
                    try {
                        return SharedDate::convertIsoDate($value);
                    } catch (Throwable) {
                        return $value;
                    }
                }

                return $value;
        }
    }

    /**
     * Shared strings: their number, the ones that are '' or '0' (empty to
     * the import), and the text of the ones heading rows use.
     *
     * Only <si> entries with a <t> or <r> are kept, as PhpSpreadsheet does,
     * so the indexes match the reader's.
     *
     * @param  array<int, true>  $needed
     * @return array{count: int, blank: array<int, string>, text: array<int, string>}
     */
    private static function scanSharedStrings(string $path, string $entry, array $needed): array
    {
        $xml = XlsxPackage::open($path, $entry);
        $blank = [];
        $text = [];
        $index = 0;

        try {
            $moved = $xml->read();
            while ($moved) {
                if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                    $node = $xml->expand();
                    $value = $node instanceof DOMElement ? self::sharedStringText($node) : null;
                    if ($value !== null) {
                        if ($value === '' || $value === '0') {
                            $blank[$index] = $value;
                        } elseif (isset($needed[$index])) {
                            $text[$index] = $value;
                        }
                        $index++;
                    }
                    $moved = $xml->next();
                    continue;
                }
                $moved = $xml->read();
            }
        } finally {
            $xml->close();
        }

        return ['count' => $index, 'blank' => $blank, 'text' => $text];
    }

    /** Text of an <si>, or null when the reader skips it (no <t> or <r>). */
    private static function sharedStringText(DOMElement $si): ?string
    {
        $hasRun = false;
        foreach ($si->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 't') {
                return StringHelper::controlCharacterOOXML2PHP($child->textContent);
            }
            if ($child instanceof DOMElement && $child->localName === 'r') {
                $hasRun = true;
            }
        }

        return $hasRun ? self::richText($si) : null;
    }

    /** Plain text of rich text (an <is> or <si>): its <t>, else its runs' <t>. */
    private static function richText(DOMElement $node): string
    {
        $runs = '';
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 't') {
                return StringHelper::controlCharacterOOXML2PHP($child->textContent);
            }
            if ($child->localName === 'r') {
                foreach ($child->childNodes as $part) {
                    if ($part instanceof DOMElement && $part->localName === 't') {
                        $runs .= StringHelper::controlCharacterOOXML2PHP($part->textContent);
                        break;
                    }
                }
            }
        }

        return $runs;
    }

    // ------------------------------------------------------------------
    // .csv
    // ------------------------------------------------------------------

    private static function inspectCsv(string $path, int $headingRow, array $csvSettings): array
    {
        $settings = array_merge(config('excel.imports.csv', []), $csvSettings);

        // The reader configured as Laravel Excel configures it; reading its
        // worksheet info resolves the encoding and the separator (sep= line
        // or inferred) the import will use.
        $reader = new Csv();
        if (array_key_exists('delimiter', $settings)) {
            $reader->setDelimiter($settings['delimiter']);
        }
        $reader->setEnclosure($settings['enclosure'] ?? '"');
        $reader->setEscapeCharacter($settings['escape_character'] ?? '\\');
        $reader->setInputEncoding($settings['input_encoding'] ?? Csv::GUESS_ENCODING);
        $reader->listWorksheetInfo($path);

        $delimiter = $reader->getDelimiter() ?? ',';
        $enclosure = $reader->getEnclosure();
        $escape = $reader->getEscapeCharacter();
        $encoding = $reader->getInputEncoding();

        $handle = self::openCsv($path, $encoding);

        try {
            // A first line "sep=;" sets the separator and is not a row.
            $firstLine = fgets($handle);
            if (!($firstLine !== false && strlen(trim($firstLine, "\r\n")) === 5 && stripos($firstLine, 'sep=') === 0)) {
                fclose($handle);
                $handle = self::openCsv($path, $encoding);
            }

            $line = 0;
            $count = 0;
            $columns = 0;
            $keys = self::headingKeys([]);
            while (($fields = self::readCsvLine($handle, $delimiter, $enclosure, $escape)) !== false) {
                $line++;
                $values = [];
                foreach ($fields as $column => $field) {
                    $value = self::csvValue($field);
                    if ($value !== null) {
                        $values[$column] = $value;
                        $columns = max($columns, $column + 1);
                    }
                }

                if ($line === $headingRow) {
                    $keys = self::headingKeys($values + array_fill(0, count($fields), null));
                    continue;
                }
                if ($line < $headingRow) {
                    continue;
                }

                foreach ($values as $column => $value) {
                    if ($value && self::isEffectiveColumn($keys, $column)) {
                        $count++;
                        break;
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        return ['rows' => $count, 'columns' => $columns];
    }

    /**
     * Opens the file as UTF-8 text past any BOM. Other encodings are
     * converted while streaming (the reader converts the whole file).
     *
     * @return resource
     */
    private static function openCsv(string $path, string $encoding)
    {
        $handle = self::openCsvStream($path, $encoding);
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            // No BOM: start again at the first byte (a filtered stream cannot seek).
            fclose($handle);
            $handle = self::openCsvStream($path, $encoding);
        }

        return $handle;
    }

    /** @return resource */
    private static function openCsvStream(string $path, string $encoding)
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the uploaded file.');
        }

        if (strtoupper($encoding) !== 'UTF-8'
            && @stream_filter_append($handle, 'convert.iconv.' . $encoding . '/UTF-8', STREAM_FILTER_READ) === false) {
            // No iconv filter for this encoding: convert the whole file, as
            // the reader itself does for non-UTF-8 files.
            fclose($handle);
            $handle = fopen('php://temp', 'w+b');
            fwrite($handle, StringHelper::convertEncoding((string) file_get_contents($path), 'UTF-8', $encoding));
            rewind($handle);
        }

        return $handle;
    }

    /** @return array<int, ?string>|false */
    private static function readCsvLine($handle, string $delimiter, string $enclosure, ?string $escape): array|false
    {
        $escape ??= '\\';
        if (PHP_VERSION_ID >= 80400 && $escape !== '') {
            return @fgetcsv($handle, null, $delimiter, $enclosure, $escape);
        }

        return fgetcsv($handle, null, $delimiter, $enclosure, $escape);
    }

    /**
     * The value the CSV reader stores: true/false become booleans, an empty
     * field stores nothing, the rest goes through the value binder.
     */
    private static function csvValue(?string $field): mixed
    {
        if ($field === null || $field === '') {
            return null;
        }
        if (strcasecmp(Calculation::getTRUE(), $field) === 0 || strcasecmp('true', $field) === 0) {
            return true;
        }
        if (strcasecmp(Calculation::getFALSE(), $field) === 0 || strcasecmp('false', $field) === 0) {
            return false;
        }

        return self::boundValue($field);
    }

    /** DefaultValueBinder: numeric strings become numbers, the rest stays. */
    private static function boundValue(?string $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match (DefaultValueBinder::dataTypeForValue($value)) {
            DataType::TYPE_NUMERIC => 0 + $value,
            DataType::TYPE_NULL    => null,
            default                => $value,
        };
    }

    // ------------------------------------------------------------------
    // Heading keys
    // ------------------------------------------------------------------

    /**
     * Which columns count. Values are keyed by the formatted heading (a
     * blank heading keys by its column index), so of several columns with
     * the same key only the last one is kept.
     *
     * @param  array<int, mixed>  $headingValues  0-based column => heading value
     * @return array{effective: array<int, bool>, last: int}
     */
    private static function headingKeys(array $headingValues): array
    {
        if ($headingValues === []) {
            return ['effective' => [], 'last' => -1];
        }

        ksort($headingValues);
        $formatted = HeadingRowFormatter::format($headingValues);
        $width = max(array_keys($formatted)) + 1;

        // Columns past the headings key by their index; a numeric heading can
        // collide with one of them, so cover those columns too.
        $last = $width - 1;
        foreach ($formatted as $key) {
            if (is_int($key) || (is_string($key) && ctype_digit($key))) {
                $last = max($last, (int) $key);
            }
        }

        $winner = [];
        for ($column = 0; $column <= $last; $column++) {
            $winner[$formatted[$column] ?? $column] = $column;
        }

        $effective = [];
        for ($column = 0; $column <= $last; $column++) {
            $effective[$column] = $winner[$formatted[$column] ?? $column] === $column;
        }

        return ['effective' => $effective, 'last' => $last];
    }

    private static function isEffectiveColumn(array $keys, int $column): bool
    {
        return $column > $keys['last'] || $keys['effective'][$column];
    }

    // ------------------------------------------------------------------
    // Other formats (.xls, .ods...)
    // ------------------------------------------------------------------

    /**
     * Formats that cannot be streamed are read in slices with Laravel
     * Excel's own chunk filter and Row::isEmpty(), as the queued chunk jobs
     * read them, so only one slice of cells is in memory at a time.
     */
    private static function inspectWithReader(string $path, string $type, int $headingRow): array
    {
        $reader = IOFactory::createReader($type);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(config('excel.imports.read_only', true));
        }
        if (method_exists($reader, 'setReadEmptyCells')) {
            $reader->setReadEmptyCells(!config('excel.imports.ignore_empty', false));
        }

        $headingImport = new class($headingRow) implements WithHeadingRow {
            public function __construct(private int $row)
            {
            }

            public function headingRow(): int
            {
                return $this->row;
            }
        };

        $rows = 0;
        $columns = 0;
        foreach ($reader->listWorksheetInfo($path) as $info) {
            $columns = max($columns, (int) $info['totalColumns']);
            $totalRows = (int) $info['totalRows'];

            for ($start = $headingRow + 1; $start <= $totalRows; $start += self::SLICE_ROWS) {
                $reader->setReadFilter(new ChunkReadFilter($headingRow, $start, self::SLICE_ROWS, $info['worksheetName']));
                $spreadsheet = $reader->load($path);

                try {
                    $sheet = $spreadsheet->getSheetByName($info['worksheetName']);
                    if ($sheet === null || $sheet->getHighestRow() < $start) {
                        continue;
                    }
                    $heading = HeadingRowExtractor::extract($sheet, $headingImport);
                    $grouping = HeadingRowExtractor::extractGrouping($heading, $headingImport);
                    $end = min($start + self::SLICE_ROWS - 1, $sheet->getHighestRow());
                    foreach ($sheet->getRowIterator($start, $end) as $row) {
                        if (!(new Row($row, $heading, $grouping))->isEmpty()) {
                            $rows++;
                        }
                    }
                } finally {
                    $spreadsheet->disconnectWorksheets();
                    unset($spreadsheet);
                }
            }
        }

        return ['rows' => $rows, 'columns' => $columns];
    }
}
