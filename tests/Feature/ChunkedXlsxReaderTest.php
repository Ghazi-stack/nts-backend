<?php

namespace Tests\Feature;

use App\Support\ChunkedXlsxReader;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Filters\ChunkReadFilter;
use Maatwebsite\Excel\Row;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;
use ZipArchive;

/**
 * Queued chunk jobs read .xlsx files with ChunkedXlsxReader. For every
 * chunk it must build exactly the cells PhpSpreadsheet's own reader builds
 * with the same chunk filter.
 */
class ChunkedXlsxReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['excel.transactions.handler' => 'null']);
        $this->dir = sys_get_temp_dir() . '/chunked-xlsx-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        IOFactory::registerReader(IOFactory::READER_XLSX, ChunkedXlsxReader::class);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_the_app_reads_xlsx_with_the_chunked_reader(): void
    {
        $this->assertInstanceOf(ChunkedXlsxReader::class, IOFactory::createReader('Xlsx'));
    }

    public function test_every_chunk_matches_phpspreadsheet(): void
    {
        $path = $this->mixedWorkbook();

        foreach (['Products', 'Second'] as $sheet) {
            for ($start = 2; $start <= 130; $start += 50) {
                $this->assertSameChunk($path, $sheet, $start, 50, true);
            }
            $this->assertSameChunk($path, $sheet, 7, 3, true);
        }
    }

    public function test_hand_written_cells_match_phpspreadsheet(): void
    {
        $path = $this->rawWorkbook();

        for ($start = 2; $start <= 8; $start += 3) {
            $this->assertSameChunk($path, 'Sheet1', $start, 3, true);
        }
        // Rows 11-13 start with a shared formula whose first cell (row 9) is
        // outside the chunk: read by the full reader, same cells.
        $this->assertSameChunk($path, 'Sheet1', 11, 3);
        $this->assertNull($this->slice($path, 'Sheet1', 11, 3));
    }

    public function test_a_shared_formula_started_outside_the_chunk_uses_the_full_reader(): void
    {
        $path = $this->rawWorkbook();
        // Row 9 holds the formula's first cell; row 10 only refers to it.
        $this->assertNull($this->slice($path, 'Sheet1', 10, 1));
        $this->assertSameChunk($path, 'Sheet1', 10, 1);
    }

    public function test_the_whole_import_sees_the_same_rows_and_cleans_up(): void
    {
        $path = $this->mixedWorkbook();
        $before = glob(config('excel.temporary_files.local_path') . '/chunk-*') ?: [];

        IOFactory::registerReader(IOFactory::READER_XLSX, Xlsx::class);
        $expected = $this->importRows($path);
        IOFactory::registerReader(IOFactory::READER_XLSX, ChunkedXlsxReader::class);
        $actual = $this->importRows($path);

        $this->assertNotEmpty($expected);
        $this->assertSame($expected, $actual);
        $this->assertSame($before, glob(config('excel.temporary_files.local_path') . '/chunk-*') ?: []);
    }

    // ------------------------------------------------------------ helpers

    private function assertSameChunk(string $path, string $sheet, int $start, int $size, bool $expectSlice = false): void
    {
        $expected = $this->load(new Xlsx(), $path, $sheet, $start, $size);
        $actual = $this->load(new ChunkedXlsxReader(), $path, $sheet, $start, $size);

        $this->assertSame($expected, $actual, "Chunk $sheet!$start+$size differs.");
        if ($expectSlice) {
            $this->assertNotNull($this->slice($path, $sheet, $start, $size), "Chunk $sheet!$start+$size was not sliced.");
        }
    }

    private function load(Xlsx $reader, string $path, string $sheetName, int $start, int $size): array
    {
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(true);
        $reader->setReadFilter(new ChunkReadFilter(1, $start, $size, $sheetName));
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getSheetByName($sheetName);

        $cells = [];
        foreach ($sheet->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            $value = $cell->getValue();
            $cells[$coordinate] = [$cell->getDataType(), $value instanceof RichText ? 'rich:' . $value->getPlainText() : $value];
        }
        ksort($cells);
        $result = [
            'sheets'  => $spreadsheet->getSheetNames(),
            'highest' => [$sheet->getHighestRow(), $sheet->getHighestColumn()],
            'cells'   => $cells,
        ];
        $spreadsheet->disconnectWorksheets();

        return $result;
    }

    private function slice(string $path, string $sheet, int $start, int $size): ?string
    {
        $reader = new ChunkedXlsxReader();
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new ChunkReadFilter(1, $start, $size, $sheet));
        $slice = (new \ReflectionMethod($reader, 'slice'))->invoke($reader, $path);
        if ($slice !== null) {
            @unlink($slice);
        }

        return $slice;
    }

    private function importRows(string $path): array
    {
        $import = new class implements OnEachRow, WithHeadingRow, SkipsEmptyRows, WithChunkReading {
            public array $rows = [];

            public function onRow(Row $row)
            {
                $this->rows[] = [$row->getIndex(), $row->toArray()];
            }

            public function chunkSize(): int
            {
                return 50;
            }
        };
        Excel::import($import, $path);

        return $import->rows;
    }

    /** Two sheets of typed values, rich text, formulas and blank rows, as Excel writes them. */
    private function mixedWorkbook(): string
    {
        $spreadsheet = new Spreadsheet();
        $first = $spreadsheet->getActiveSheet();
        $first->setTitle('Products');
        $second = $spreadsheet->createSheet();
        $second->setTitle('Second');

        foreach ([$first, $second] as $offset => $sheet) {
            $sheet->fromArray(['SKU', 'Name', 'Price', 'Active', 'Notes', 'Code'], null, 'A1');
            for ($row = 2; $row <= 140 - $offset * 30; $row++) {
                if ($row % 17 === 0) {
                    continue; // blank row
                }
                $sheet->setCellValueExplicit("A$row", 'SKU-' . $row, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("B$row", $row % 5 === 0 ? '0' : "Item $row", DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("C$row", $row % 7 === 0 ? 0 : $row * 1.25, DataType::TYPE_NUMERIC);
                $sheet->setCellValueExplicit("D$row", $row % 2 === 0, DataType::TYPE_BOOL);
                if ($row % 3 === 0) {
                    $rich = new RichText();
                    $rich->createTextRun('Bold ')->getFont()->setBold(true);
                    $rich->createText((string) $row);
                    $sheet->setCellValue("E$row", $rich);
                }
                if ($row % 11 === 0) {
                    $sheet->setCellValue("F$row", "=C$row*2");
                } elseif ($row % 13 === 0) {
                    $sheet->setCellValueExplicit("F$row", ' ', DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValueExplicit("F$row", '00' . $row, DataType::TYPE_STRING);
                }
            }
        }

        $path = $this->dir . '/mixed.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /** Cell forms PhpSpreadsheet's writer never produces. */
    private function rawWorkbook(): string
    {
        $shared = '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<si><t>SKU</t></si><si><t>Name</t></si><si/><si><t>0</t></si>'
            . '<si><r><rPr><b/></rPr><t>Bold</t></r><r><t> run</t></r></si><si><t xml:space="preserve"> </t></si>'
            . '<si><t>_x000D_x</t></si><si><t>Price</t></si></sst>';
        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:D13"/><cols><col min="1" max="1" width="20" customWidth="1"/></cols><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>6</v></c></row>'
            . '<row r="2" ht="30" customHeight="1"><c r="A2" t="s"><v>2</v></c><c r="B2" t="s"><v>3</v></c><c r="C2" t="s"><v>5</v></c></row>'
            . '<row r="3"><c r="A3" t="inlineStr"><is><t>0</t></is></c><c r="B3" t="inlineStr"><is><r><t>a</t></r><r><t>b</t></r></is></c></row>'
            . '<row r="4" spans="1:3"/>'
            . '<row r="5"><c r="A5" t="e"/><c r="B5" t="e"><v>#N/A</v></c><c r="C5" t="b"><v>1</v></c></row>'
            . '<row r="6"><c r="A6" t="str"><f>"x"&amp;"y"</f><v>xy</v></c><c r="B6"><v>1.5E-3</v></c><c r="C6" t="n"><v>0</v></c></row>'
            . '<row r="7"><c r="A7" t="d"><v>2024-02-29T00:00:00</v></c><c r="D7" s="1"/></row>'
            . '<row r="8"><c r="A8"><v>007</v></c><c r="B8" t="s"><v>4</v></c></row>'
            . '<row r="9"><c r="A9"><f t="shared" ref="A9:A11" si="0">B9*2</f><v>2</v></c><c r="B9"><v>1</v></c></row>'
            . '<row r="10"><c r="A10"><f t="shared" si="0"/><v>4</v></c><c r="B10"><v>2</v></c></row>'
            . '<row r="11"><c r="A11"><f t="shared" si="0"/><v>6</v></c><c r="B11"><v>3</v></c></row>'
            . '<row r="13"><c r="D13" t="s"><v>5</v></c></row>'
            . '</sheetData><mergeCells count="1"><mergeCell ref="C2:D2"/></mergeCells></worksheet>';

        $path = $this->dir . '/raw.xlsx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/><sheet name="Other" sheetId="2" r:id="rId2"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->addFromString('xl/worksheets/sheet2.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row><row r="2"><c r="A2"><v>9</v></c></row></sheetData></worksheet>');
        $zip->addFromString('xl/sharedStrings.xml', $shared);
        $zip->close();

        return $path;
    }
}
