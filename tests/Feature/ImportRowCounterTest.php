<?php

namespace Tests\Feature;

use App\Support\ImportRowCounter;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Row;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;
use ZipArchive;

/**
 * ImportRowCounter must count exactly the rows the real import hands to
 * onRow(): Laravel Excel with WithHeadingRow + SkipsEmptyRows + chunk
 * reading, as ProductImport uses it. Each case runs the real import on the
 * same file and compares.
 */
class ImportRowCounterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // The reference import needs no database.
        config(['excel.transactions.handler' => 'null']);
        $this->dir = sys_get_temp_dir() . '/import-row-counter-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- CSV

    public function test_csv_zero_values_are_empty_and_spaces_are_not(): void
    {
        $path = $this->csv(implode("\n", [
            'SKU,Name,Price',
            '0,,',          // numeric 0: empty
            '"0","",""',    // quoted "0" is still the number 0: empty
            '0.0,-0,+0',    // all numeric zero: empty
            ' ,,',          // a space: not empty
            '00,,',         // "00" stays a string: not empty
            ' 0,,',         // " 0" stays a string: not empty
            'false,FALSE,', // booleans false: empty
            'true,,',       // boolean true: not empty
            ',,',           // blank cells: empty
            '',             // blank line: empty
            'A1,Widget,9',  // ordinary row
            '0,Mixed,0',    // mixed: not empty
            '=1-1,,',       // formula text: not empty
        ]) . "\n");

        $this->assertCounterMatchesImport($path, 'csv', 7);
    }

    public function test_csv_separator_line_bom_and_semicolons(): void
    {
        $path = $this->csv("\xEF\xBB\xBF" . "sku;name\n0;\nA;B\n;\n ;\n");
        $this->assertCounterMatchesImport($path, 'csv', 2);

        $path = $this->csv("sep=;\nsku;name\n0;0\nA;B\nC;\n");
        $this->assertCounterMatchesImport($path, 'csv', 2);
    }

    public function test_csv_in_utf16_is_converted_like_the_reader(): void
    {
        $text = "sku,name\n0,\nÄ,B\n,\nC,\n";
        $path = $this->csv("\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'));
        $this->assertCounterMatchesImport($path, 'csv', 2);
    }

    public function test_csv_value_under_a_duplicate_heading_only_counts_in_the_last_column(): void
    {
        // Both columns key as "sku": the import keeps the second column's value.
        $path = $this->csv("SKU,Sku,Name\nA,,\n,B,\n,,C\n");
        $this->assertCounterMatchesImport($path, 'csv', 2);
    }

    public function test_txt_upload_is_counted_as_csv(): void
    {
        $path = $this->dir . '/upload.txt';
        file_put_contents($path, "sku,name\n0,\nA,B\n");
        $this->assertSame(1, ImportRowCounter::count($path, 'txt'));
    }

    // --------------------------------------------------------------- XLSX

    public function test_xlsx_written_by_phpspreadsheet(): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['SKU', 'Name', 'Price'], null, 'A1');
        $rows = [
            2 => [['0', DataType::TYPE_STRING]],             // shared string "0": empty
            3 => [[0, DataType::TYPE_NUMERIC]],              // number 0: empty
            4 => [[' ', DataType::TYPE_STRING]],             // shared string " ": not empty
            5 => [[false, DataType::TYPE_BOOL]],             // false: empty
            6 => [[true, DataType::TYPE_BOOL]],              // true: not empty
            7 => [['', DataType::TYPE_STRING]],              // "": empty
            8 => [['=1-1', DataType::TYPE_FORMULA]],         // formula: not empty
            9 => [['0', DataType::TYPE_STRING], ['', DataType::TYPE_STRING], [0, DataType::TYPE_NUMERIC]], // all empty
            10 => [['', DataType::TYPE_STRING], ['Widget', DataType::TYPE_STRING]], // mixed: not empty
            12 => [[0.0, DataType::TYPE_NUMERIC], [null, DataType::TYPE_NULL], ['A', DataType::TYPE_STRING]],
        ];
        foreach ($rows as $row => $cells) {
            foreach ($cells as $index => [$value, $type]) {
                $sheet->setCellValueExplicit([$index + 1, $row], $value, $type);
            }
        }
        $rich = new RichText();
        $rich->createText('');
        $rich->createTextRun('0');
        $sheet->setCellValue('A13', $rich); // rich text "0": empty
        $rich = new RichText();
        $rich->createTextRun('Bold');
        $sheet->setCellValue('B14', $rich); // rich text: not empty
        // Row 11 is blank: nothing written.

        $path = $this->dir . '/written.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();

        $this->assertCounterMatchesImport($path, 'xlsx', 6);
    }

    public function test_xlsx_multiple_worksheets_each_have_a_heading_row(): void
    {
        $spreadsheet = new Spreadsheet();
        $first = $spreadsheet->getActiveSheet();
        $first->fromArray([['SKU', 'Name'], ['A', 'One'], [null, null], ['B', 'Two']], null, 'A1', true);
        $second = $spreadsheet->createSheet();
        $second->setTitle('More');
        $second->fromArray([['SKU', 'Name'], ['C', 'Three'], ['0', '0']], null, 'A1', true);
        $third = $spreadsheet->createSheet();
        $third->setTitle('Only heading');
        $third->fromArray([['SKU', 'Name']], null, 'A1', true);

        $path = $this->dir . '/sheets.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();

        $this->assertCounterMatchesImport($path, 'xlsx', 3);
    }

    /**
     * Hand-written XML for what PhpSpreadsheet's writer never produces:
     * inline strings, cells and rows without references, self-closing rows,
     * an <si> the reader skips (shifting later indexes), error cells,
     * shared formulas and a duplicate heading.
     */
    public function test_xlsx_inline_strings_shared_string_indexes_and_raw_cells(): void
    {
        $shared = '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<si><t>SKU</t></si>'        // 0
            . '<si><t>Name</t></si>'       // 1
            . '<si/>'                      // skipped by the reader: no index
            . '<si><t>0</t></si>'          // 2
            . '<si><t xml:space="preserve"> </t></si>' // 3
            . '<si><r><t>0</t></r></si>'   // 4 rich "0"
            . '<si><t>Sku</t></si>'        // 5
            . '<si><t>_x0030_</t></si>'    // 6 stays "_x0030_": only control characters are decoded
            . '<si><t>Price</t></si>'      // 7
            . '</sst>';

        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>7</v></c></row>'
            . '<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="s"><v>4</v></c><c r="C2" t="s"><v>2</v></c></row>' // all "0": empty
            . '<row r="3"><c r="A3" t="s"><v>3</v></c></row>'                    // " ": not empty
            . '<row r="4"><c r="A4" t="inlineStr"><is><t>0</t></is></c></row>'   // inline "0": empty
            . '<row r="5"><c r="A5" t="inlineStr"><is><r><t>x</t></r></is></c><c r="B5" t="s"><v>2</v></c></row>' // not empty, then empty
            . '<row r="6" spans="1:3"/>'                                           // self-closing: empty
            . '<row r="7"><c><v>5</v></c><c/></row>'                               // no references: not empty
            . '<row r="8"><c r="B8" t="e"/></row>'                                 // error cell: not empty
            . '<row r="9"><c r="A9"><f t="shared" ref="A9:A10" si="0">1-1</f><v>0</v></c></row>' // formula: not empty
            . '<row r="10"><c r="A10"><f t="shared" si="0"/><v>0</v></c></row>'   // shared formula: not empty
            . '<row r="11"><c r="A11" t="n"><v>0</v></c><c r="B11" t="b"><v>0</v></c><c r="C11" t="str"><v>0</v></c></row>' // empty
            . '<row r="12"><c r="A12" t="s"><v>0</v></c></row>'                  // "SKU" text under A: not empty
            . '<row r="13"><c r="D13" t="inlineStr"><is><t> </t></is></c></row>' // column past the headings: not empty
            . '<row r="14"><c r="C14" t="s"><v>6</v></c></row>'                  // "_x0030_": not empty
            . '</sheetData></worksheet>';

        $path = $this->rawXlsx(['Sheet1' => $sheet], $shared);
        $this->assertCounterMatchesImport($path, 'xlsx', 9);
    }

    public function test_xlsx_value_under_a_duplicate_heading_only_counts_in_the_last_column(): void
    {
        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="inlineStr"><is><t>SKU</t></is></c><c r="B1" t="inlineStr"><is><t>Sku</t></is></c></row>'
            . '<row r="2"><c r="A2" t="inlineStr"><is><t>A</t></is></c></row>' // overwritten by empty B2: empty
            . '<row r="3"><c r="B3" t="inlineStr"><is><t>B</t></is></c></row>' // not empty
            . '</sheetData></worksheet>';

        $path = $this->rawXlsx(['Sheet1' => $sheet]);
        $this->assertCounterMatchesImport($path, 'xlsx', 1);
    }

    public function test_xlsx_counts_without_loading_the_workbook(): void
    {
        // 3,000 x 40 = 120,000 cells. Loading them would take well over
        // 100 MB; the streaming count must not grow with the cells.
        $path = $this->largeXlsx(3000, 40);
        $before = memory_get_usage(true);
        memory_reset_peak_usage();

        $result = ImportRowCounter::inspect($path, 'xlsx');

        $this->assertSame(['rows' => 3000, 'columns' => 40], $result);
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage(true) - $before);
    }

    public function test_xls_is_counted_in_slices(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([['SKU', 'Name'], ['0', null], ['A', 'B'], [null, null], [' ', null]], null, 'A1', true);
        $path = $this->dir . '/legacy.xls';
        IOFactory::createWriter($spreadsheet, 'Xls')->save($path);
        $spreadsheet->disconnectWorksheets();

        $this->assertCounterMatchesImport($path, 'xls', 2);
    }

    public function test_unreadable_file_throws(): void
    {
        $path = $this->dir . '/broken.xlsx';
        file_put_contents($path, 'not a zip');

        $this->expectException(\Throwable::class);
        ImportRowCounter::count($path, 'xlsx');
    }

    // ------------------------------------------------------------ helpers

    private function assertCounterMatchesImport(string $path, string $extension, int $expected): void
    {
        $import = new class implements OnEachRow, WithHeadingRow, SkipsEmptyRows, WithChunkReading {
            public int $rows = 0;

            public array $seen = [];

            public function onRow(Row $row)
            {
                $this->rows++;
                $this->seen[] = $row->getIndex() . ':' . json_encode($row->toArray(null, false, false));
            }

            public function chunkSize(): int
            {
                return 50; // ProductImport::chunkSize()
            }
        };
        Excel::import($import, $path);

        $this->assertSame($expected, $import->rows, "The real import processed a different number of rows than the test expects:\n" . implode("\n", $import->seen));
        $this->assertSame($import->rows, ImportRowCounter::count($path, $extension), 'The counter disagrees with the real import.');
    }

    private function csv(string $contents): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.csv';
        file_put_contents($path, $contents);

        return $path;
    }

    /** @param array<string, string> $sheets name => worksheet XML */
    private function rawXlsx(array $sheets, ?string $sharedStrings = null): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.xlsx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);

        $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $workbookSheets = '';
        $workbookRels = '';
        $index = 0;
        foreach ($sheets as $name => $xml) {
            $index++;
            $zip->addFromString("xl/worksheets/sheet{$index}.xml", $xml);
            $types .= '<Override PartName="/xl/worksheets/sheet' . $index . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $workbookSheets .= '<sheet name="' . $name . '" sheetId="' . $index . '" r:id="rId' . $index . '"/>';
            $workbookRels .= '<Relationship Id="rId' . $index . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $index . '.xml"/>';
        }
        if ($sharedStrings !== null) {
            $zip->addFromString('xl/sharedStrings.xml', $sharedStrings);
            $types .= '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>';
            $workbookRels .= '<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';
        }

        $zip->addFromString('[Content_Types].xml', $types . '</Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $workbookSheets . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $workbookRels . '</Relationships>');
        $zip->close();

        return $path;
    }

    /** A wide sheet of inline strings, written straight to the zip. */
    private function largeXlsx(int $rows, int $columns): string
    {
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        for ($row = 1; $row <= $rows + 1; $row++) {
            $xml .= '<row r="' . $row . '">';
            for ($column = 1; $column <= $columns; $column++) {
                $xml .= '<c r="' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column) . $row . '"><v>' . ($row * $column) . '</v></c>';
            }
            $xml .= '</row>';
        }

        return $this->rawXlsx(['Sheet1' => $xml . '</sheetData></worksheet>']);
    }
}
