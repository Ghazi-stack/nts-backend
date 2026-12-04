<?php

namespace App\Support;

use Closure;
use DOMElement;
use Maatwebsite\Excel\Filters\ChunkReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * The .xlsx reader for Laravel Excel's queued chunk jobs (IC-03).
 *
 * Each ReadChunk job loads the file with a ChunkReadFilter that keeps the
 * heading row and its 50 rows. PhpSpreadsheet still parses the whole sheet
 * and all shared strings as SimpleXML to do that: for 20,003 x 55 cells
 * that is about 1.9 GB per chunk job, for every one of ~400 jobs.
 *
 * With such a filter in data-only mode, this reader first streams those
 * rows out of the file into a small workbook (the heading row and the
 * chunk's rows, copied as they are, with only the shared strings they use),
 * then lets PhpSpreadsheet read that. The cells PhpSpreadsheet builds are
 * the same, because it reads the same cell XML; only the parts a data-only
 * read never looks at (styles, other sheets' cells, media) are left out.
 *
 * Anything it cannot copy faithfully goes to the normal reader: a shared
 * formula whose first cell is outside the chunk, rows or cells without
 * references, formatted reads (read_only off), or any other filter.
 */
class ChunkedXlsxReader extends Xlsx
{
    /** Parts of the worksheet that come before the cells and can matter to a data-only read. */
    private const SHEET_PREAMBLE = ['sheetPr', 'dimension', 'sheetViews', 'sheetFormatPr', 'cols'];

    public function load(string $filename, int $flags = 0): Spreadsheet
    {
        $slice = null;
        try {
            $slice = $this->slice($filename);
        } catch (Throwable $e) {
            // The normal reader reads it (and reports any real problem with the file).
            \Illuminate\Support\Facades\Log::warning("Import chunk could not be sliced; reading the whole sheet", ["error" => $e->getMessage()]);
            $slice = null;
        }

        if ($slice === null) {
            return parent::load($filename, $flags);
        }

        try {
            return parent::load($slice, $flags);
        } finally {
            @unlink($slice);
        }
    }

    /**
     * Path of a workbook holding only the rows the chunk filter keeps, or
     * null when the normal reader should read the file.
     */
    private function slice(string $filename): ?string
    {
        $filter = $this->getReadFilter();
        if (!$filter instanceof ChunkReadFilter || !$this->getReadDataOnly()) {
            return null;
        }

        [$headingRow, $startRow, $endRow, $sheetName] = Closure::bind(
            fn () => [$this->headingRow, $this->startRow, $this->endRow, $this->worksheetName],
            $filter,
            ChunkReadFilter::class
        )();
        if (!is_string($sheetName) || $sheetName === '') {
            return null;
        }

        $zip = new ZipArchive();
        if ($zip->open($filename, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $parts = XlsxPackage::parts($zip);
            $target = null;
            foreach ($parts['sheets'] as $sheet) {
                if ($sheet['name'] === $sheetName) {
                    $target = $sheet['entry'];
                }
            }
            if ($target === null) {
                return null;
            }

            $rows = $this->keptRows($filename, $target, (int) $headingRow, (int) $startRow, (int) $endRow);
            if ($rows === null) {
                return null;
            }

            $strings = null;
            if ($rows['strings'] !== []) {
                if ($parts['sharedStrings'] === null) {
                    return null;
                }
                $strings = $this->keptStrings($filename, $parts['sharedStrings'], $rows['strings']);
                if ($strings === null) {
                    return null;
                }
                foreach ($rows['stringCells'] as $value) {
                    $value->nodeValue = (string) $strings['map'][(int) $value->nodeValue];
                }
            }

            return $this->writeSlice($zip, $filename, $parts, $target, $rows, $strings);
        } finally {
            $zip->close();
        }
    }

    /**
     * The heading row and the chunk's rows, streamed out of the sheet.
     *
     * @return array{root: string, rootName: string, preamble: string, sheetDataName: string, rows: list<DOMElement>, strings: array<int, true>, stringCells: list<\DOMNode>}|null
     */
    private function keptRows(string $filename, string $entry, int $headingRow, int $startRow, int $endRow): ?array
    {
        $xml = XlsxPackage::open($filename, $entry);
        $result = ['root' => '', 'rootName' => '', 'preamble' => '', 'sheetDataName' => 'sheetData', 'rows' => [], 'strings' => [], 'stringCells' => []];
        $sharedFormulas = [];

        try {
            $advance = true;
            while (!$advance || $xml->read()) {
                $advance = true;
                if ($xml->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }

                if ($xml->depth === 0) {
                    $result['root'] = self::startTag($xml);
                    $result['rootName'] = $xml->name;
                    continue;
                }

                if ($xml->depth === 1) {
                    if ($xml->localName === 'sheetData') {
                        $result['sheetDataName'] = $xml->name;
                        if ($xml->isEmptyElement) {
                            break;
                        }
                        continue;
                    }
                    if (in_array($xml->localName, self::SHEET_PREAMBLE, true)) {
                        $result['preamble'] .= $xml->readOuterXml();
                    }
                    if (!$xml->next()) {
                        break;
                    }
                    $advance = false;
                    continue;
                }

                if ($xml->depth !== 2 || $xml->localName !== 'row') {
                    continue;
                }

                $number = $xml->getAttribute('r');
                if ($number === null || !ctype_digit($number)) {
                    return null; // rows numbered by position: keep the original layout
                }
                $number = (int) $number;

                if ($number !== $headingRow && ($number < $startRow || $number >= $endRow)) {
                    if ($number >= $endRow && $number > $headingRow) {
                        break; // rows are in order: the chunk is complete
                    }
                    if (!$xml->next()) {
                        break;
                    }
                    $advance = false;
                    continue;
                }

                $row = $xml->expand(new \DOMDocument());
                if (!$row instanceof DOMElement) {
                    return null;
                }
                foreach ($row->childNodes as $cell) {
                    if (!$cell instanceof DOMElement || $cell->localName !== 'c') {
                        continue;
                    }
                    if (!$cell->hasAttribute('r')) {
                        return null; // cells placed by position: keep the original layout
                    }
                    foreach ($cell->childNodes as $part) {
                        if (!$part instanceof DOMElement) {
                            continue;
                        }
                        if ($part->localName === 'f' && strtolower($part->getAttribute('t')) === 'shared') {
                            $index = $part->getAttribute('si');
                            if ($part->hasAttribute('ref')) {
                                $sharedFormulas[$index] = true;
                            } elseif (!isset($sharedFormulas[$index])) {
                                return null; // its first cell is outside the chunk
                            }
                        }
                        if ($part->localName === 'v' && $cell->getAttribute('t') === 's' && $part->nodeValue !== '') {
                            $result['strings'][(int) $part->nodeValue] = true;
                            $result['stringCells'][] = $part;
                        }
                    }
                }
                $result['rows'][] = $row;
                if (!$xml->next()) {
                    break;
                }
                $advance = false;
            }
        } finally {
            $xml->close();
        }

        return $result['root'] === '' ? null : $result;
    }

    /**
     * The shared strings the kept rows use, renumbered from 0. Indexes count
     * only the entries PhpSpreadsheet keeps (an <si> with a <t> or <r>).
     *
     * @param  array<int, true>  $needed
     * @return array{root: string, rootName: string, items: list<string>, map: array<int, int>}|null
     */
    private function keptStrings(string $filename, string $entry, array $needed): ?array
    {
        ksort($needed);
        $xml = XlsxPackage::open($filename, $entry);
        $result = ['root' => '', 'rootName' => '', 'items' => [], 'map' => []];
        $index = 0;
        $last = array_key_last($needed);

        try {
            $moved = $xml->read();
            while ($moved) {
                if ($xml->nodeType === XMLReader::ELEMENT && $xml->depth === 0) {
                    $result['root'] = self::startTag($xml);
                    $result['rootName'] = $xml->name;
                } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->depth === 1 && $xml->localName === 'si') {
                    $node = $xml->expand(new \DOMDocument());
                    if ($node instanceof DOMElement && self::isKeptString($node)) {
                        if (isset($needed[$index])) {
                            $result['map'][$index] = count($result['items']);
                            $result['items'][] = $node->ownerDocument->saveXML($node);
                        }
                        if ($index === $last) {
                            break;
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

        // A missing string makes PhpSpreadsheet fail: let it, on the full file.
        return count($result['map']) === count($needed) && $result['root'] !== '' ? $result : null;
    }

    private static function isKeptString(DOMElement $si): bool
    {
        foreach ($si->childNodes as $child) {
            if ($child instanceof DOMElement && ($child->localName === 't' || $child->localName === 'r')) {
                return true;
            }
        }

        return false;
    }

    /** The small workbook: the same package, with the sliced sheet and strings. */
    private function writeSlice(ZipArchive $source, string $filename, array $parts, string $target, array $rows, ?array $strings): string
    {
        $directory = config('excel.temporary_files.local_path', storage_path('framework/cache/laravel-excel'));
        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
        $path = $directory . DIRECTORY_SEPARATOR . 'chunk-' . bin2hex(random_bytes(12)) . '.xlsx';

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . $rows['root'] . $rows['preamble'] . '<' . $rows['sheetDataName'] . '>';
        foreach ($rows['rows'] as $row) {
            $sheetXml .= $row->ownerDocument->saveXML($row);
        }
        $sheetXml .= '</' . $rows['sheetDataName'] . '></' . $rows['rootName'] . '>';

        $otherSheets = [];
        foreach ($parts['sheets'] as $sheet) {
            if ($sheet['entry'] !== $target) {
                $otherSheets[$sheet['entry']] = true;
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Unable to write the chunk workbook.');
        }

        try {
            for ($i = 0; $i < $source->numFiles; $i++) {
                $name = $source->getNameIndex($i);
                if ($name === $target) {
                    $zip->addFromString($name, $sheetXml);
                } elseif (isset($otherSheets[$name])) {
                    // Other sheets are not read by this chunk: keep them, empty.
                    $xml = XlsxPackage::open($filename, $name);
                    try {
                        while ($xml->read() && $xml->nodeType !== XMLReader::ELEMENT) {
                        }
                        $prefix = $xml->prefix !== '' ? $xml->prefix . ':' : '';
                        $zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                            . self::startTag($xml) . '<' . $prefix . 'sheetData/></' . $xml->name . '>');
                    } finally {
                        $xml->close();
                    }
                } elseif ($name === $parts['sharedStrings']) {
                    $zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                        . ($strings !== null
                            ? $strings['root'] . implode('', $strings['items']) . '</' . $strings['rootName'] . '>'
                            : '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>'));
                } elseif (!str_ends_with($name, '/') && !preg_match('#(^|/)(media|printerSettings)/|calcChain\.xml$|thumbnail#i', $name)) {
                    // Workbook, relationships, styles... (media and the
                    // calculation chain are never read in data-only mode).
                    $zip->addFromString($name, (string) $source->getFromIndex($i));
                }
            }
        } finally {
            $zip->close();
        }

        return $path;
    }

    /** The current element's start tag, with its attributes and namespace declarations. */
    private static function startTag(XMLReader $xml): string
    {
        $tag = '<' . $xml->name;
        if ($xml->moveToFirstAttribute()) {
            do {
                $tag .= ' ' . $xml->name . '="' . htmlspecialchars($xml->value, ENT_XML1 | ENT_QUOTES) . '"';
            } while ($xml->moveToNextAttribute());
            $xml->moveToElement();
        }

        return $tag . '>';
    }
}
