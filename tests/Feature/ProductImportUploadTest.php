<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\ProductController;
use App\Imports\ProductImport;
use App\Services\ProductImportLock;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Row;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * POST /api/admin/products/import-csv: one import per store (IC-02), size,
 * row and column limits (IC-04), and the lock's whole lifecycle. The
 * controller runs with the store context the store.hash / tenant.dashboard
 * middleware set; the queue is faked, so no product is written.
 */
class ProductImportUploadTest extends TestCase
{
    private const STORE_A = 'store-aaaaaaaaaaaa';
    private const STORE_B = 'store-bbbbbbbbbbbb';

    private string $dir;

    private array $importsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['excel.transactions.handler' => 'null']);
        Queue::fake();
        $this->dir = sys_get_temp_dir() . '/product-import-upload-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->importsBefore = glob(storage_path('app/imports/*')) ?: [];
    }

    protected function tearDown(): void
    {
        foreach (array_diff(glob(storage_path('app/imports/*')) ?: [], $this->importsBefore) as $file) {
            @unlink($file);
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_three_uploads_for_one_store_accept_the_first_and_refuse_the_next_two(): void
    {
        $file = $this->workbook(5);

        $first = $this->upload(self::STORE_A, 11, $file);
        $second = $this->upload(self::STORE_A, 11, $file);
        $third = $this->upload(self::STORE_A, 11, $file);

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(['success', 'progress_key'], array_keys($first->getData(true)));
        $this->assertTrue($first->getData(true)['success']);
        $this->assertMatchesRegularExpression('/^import_progress_s11_[0-9a-f-]{36}$/', $first->getData(true)['progress_key']);
        $this->assertSame(5, Cache::get($first->getData(true)['progress_key'] . '_total'));

        foreach ([$second, $third] as $refused) {
            $this->assertSame(409, $refused->getStatusCode());
            $this->assertSame(['error' => 'A product import is already running for this store. Wait for it to finish, then try again.'], $refused->getData(true));
        }

        // Only the first upload was queued and stored.
        Queue::assertPushed(\Maatwebsite\Excel\Jobs\QueueImport::class, 1);
        $this->assertCount(1, $this->newImportFiles());
        $this->assertSame($first->getData(true)['progress_key'], ProductImportLock::holder(self::STORE_A));
    }

    public function test_different_stores_import_at_the_same_time(): void
    {
        $file = $this->workbook(3);

        $this->assertSame(200, $this->upload(self::STORE_A, 11, $file)->getStatusCode());
        $this->assertSame(200, $this->upload(self::STORE_B, 12, $file)->getStatusCode());
        $this->assertSame(409, $this->upload(self::STORE_A, 11, $file)->getStatusCode());
    }

    public function test_the_lock_is_released_when_the_last_chunk_finishes(): void
    {
        $key = $this->upload(self::STORE_A, 11, $this->workbook(3))->getData(true)['progress_key'];

        $this->importFor(self::STORE_A, $key)->finalizeProgress();

        $this->assertNull(ProductImportLock::holder(self::STORE_A));
        $this->assertSame('completed', Cache::get($key)['status']);
        $this->assertSame(200, $this->upload(self::STORE_A, 11, $this->workbook(3))->getStatusCode());
    }

    public function test_the_lock_is_released_when_a_chunk_fails_for_good(): void
    {
        $key = $this->upload(self::STORE_A, 11, $this->workbook(3))->getData(true)['progress_key'];

        // What the worker calls once a ReadChunk job has used up its tries.
        $chunk = (new \ReflectionClass(\Maatwebsite\Excel\Jobs\ReadChunk::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($chunk, 'import'))->setValue($chunk, $this->importFor(self::STORE_A, $key));
        (new \ReflectionProperty($chunk, 'temporaryFile'))->setValue($chunk, new \Maatwebsite\Excel\Files\LocalTemporaryFile($this->dir . '/unused.tmp'));
        $chunk->failed(new \RuntimeException('Worker timed out'));

        $this->assertNull(ProductImportLock::holder(self::STORE_A));
        $this->assertSame('failed', Cache::get($key)['status']);
    }

    public function test_the_lock_is_released_when_the_import_cannot_be_queued(): void
    {
        Excel::shouldReceive('queueImport')->once()->andThrow(new \RuntimeException('Queue unavailable'));

        try {
            $this->upload(self::STORE_A, 11, $this->workbook(3));
            $this->fail('The dispatch failure should propagate as before.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Queue unavailable', $e->getMessage());
        }

        $this->assertNull(ProductImportLock::holder(self::STORE_A));
        $this->assertSame([], $this->newImportFiles());
    }

    public function test_an_unreadable_spreadsheet_keeps_its_response_and_releases_the_lock(): void
    {
        $path = $this->dir . '/broken.xlsx';
        copy($this->workbook(3), $path);
        $zip = new \ZipArchive();
        $zip->open($path);
        $zip->deleteName('xl/workbook.xml');
        $zip->close();

        $response = $this->upload(self::STORE_A, 11, $path);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['error' => 'Unable to read the uploaded spreadsheet.'], $response->getData(true));
        $this->assertNull(ProductImportLock::holder(self::STORE_A));
        $this->assertSame([], $this->newImportFiles());
    }

    public function test_row_limit(): void
    {
        config(['imports.products.maxRows' => 4]);

        $this->assertSame(200, $this->upload(self::STORE_B, 12, $this->workbook(4, blankRows: 3))->getStatusCode());

        $error = $this->rejected(self::STORE_A, 11, $this->workbook(5));
        $this->assertSame('The file has 5 rows. Product imports can take at most 4 rows per file: split it into smaller files and import them one after another.', $error);
        $this->assertNull(ProductImportLock::holder(self::STORE_A));
        $this->assertCount(1, $this->newImportFiles());
    }

    public function test_column_limit(): void
    {
        config(['imports.products.maxColumns' => 3]);

        $error = $this->rejected(self::STORE_A, 11, $this->workbook(2, columns: 4));
        $this->assertSame('The file has 4 columns. Product imports can take at most 3 columns: remove the columns you do not need.', $error);
        $this->assertNull(ProductImportLock::holder(self::STORE_A));
    }

    public function test_file_size_limit(): void
    {
        config(['imports.products.maxFileSizeKb' => 1]);

        $error = $this->rejected(self::STORE_A, 11, $this->workbook(50));
        $this->assertSame('Product import files can be at most 1 KB.', $error);
        // Refused before the lock or any storage.
        $this->assertNull(ProductImportLock::holder(self::STORE_A));
        $this->assertSame([], $this->newImportFiles());
    }

    public function test_an_expired_lock_no_longer_blocks(): void
    {
        $this->upload(self::STORE_A, 11, $this->workbook(3));

        $this->travel(ProductImportLock::seconds() + 1)->seconds();

        $this->assertSame(200, $this->upload(self::STORE_A, 11, $this->workbook(3))->getStatusCode());
    }

    public function test_each_chunk_extends_the_lock(): void
    {
        $key = $this->upload(self::STORE_A, 11, $this->workbook(3))->getData(true)['progress_key'];

        $this->travel(ProductImportLock::seconds() - 60)->seconds();
        $events = $this->importFor(self::STORE_A, $key)->registerEvents();
        $events[\Maatwebsite\Excel\Events\AfterChunk::class]();
        $this->travel(120)->seconds();

        $this->assertSame($key, ProductImportLock::holder(self::STORE_A));
        $this->assertSame(409, $this->upload(self::STORE_A, 11, $this->workbook(3))->getStatusCode());
    }

    public function test_only_the_owner_releases_and_a_finished_import_never_blocks(): void
    {
        $this->assertTrue(ProductImportLock::acquire(self::STORE_A, 'import_progress_s11_owner'));
        ProductImportLock::release(self::STORE_A, 'import_progress_s11_other');
        $this->assertSame('import_progress_s11_owner', ProductImportLock::holder(self::STORE_A));
        $this->assertFalse(ProductImportLock::acquire(self::STORE_A, 'import_progress_s11_next'));

        // The owner's import reached a final status but its lock was not released.
        Cache::put('import_progress_s11_owner', ['status' => 'completed_with_errors'], 60);
        $this->assertTrue(ProductImportLock::acquire(self::STORE_A, 'import_progress_s11_next'));
    }

    public function test_a_cancelled_import_no_longer_blocks_while_its_chunks_drain(): void
    {
        $first = $this->upload(self::STORE_A, 11, $this->workbook(3))->getData(true)['progress_key'];
        $this->assertSame(409, $this->upload(self::STORE_A, 11, $this->workbook(3))->getStatusCode());

        // What POST /products/cancel-import sets; the remaining chunks then skip every row.
        Cache::put($first . '_cancel', true, 600);

        $second = $this->upload(self::STORE_A, 11, $this->workbook(3));
        $this->assertSame(200, $second->getStatusCode());
        $second = $second->getData(true)['progress_key'];
        $this->assertSame($second, ProductImportLock::holder(self::STORE_A));

        // The cancelled import finishing later does not release the new lock.
        $this->importFor(self::STORE_A, $first)->finalizeProgress();
        $this->assertSame($second, ProductImportLock::holder(self::STORE_A));
    }

    public function test_progress_completes_when_the_file_has_blank_rows(): void
    {
        $path = $this->workbook(120, blankRows: 7);
        $key = 'import_progress_s11_' . \Illuminate\Support\Str::uuid();
        $total = \App\Support\ImportRowCounter::count($path, 'xlsx');
        Cache::put($key . '_total', $total, 600);

        // The real queued chunk import, with rows recorded instead of written.
        config(['queue.default' => 'sync']);
        $this->app->forgetInstance('queue');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('queue');
        Excel::import(new RecordingProductImport(11, $key, $path), $path);

        $progress = Cache::get($key);
        $this->assertSame(120, $total);
        $this->assertSame('completed', $progress['status']);
        $this->assertSame($total, $progress['current']);
        $this->assertSame($total, $progress['total']);
    }

    // ------------------------------------------------------------ helpers

    private function upload(string $storeHash, int $storeId, string $path)
    {
        $request = Request::create('/api/admin/products/import-csv', 'POST', [], [], [
            'file' => new UploadedFile($path, 'products.' . pathinfo($path, PATHINFO_EXTENSION), null, null, true),
        ]);
        $request->attributes->set('store_hash', $storeHash);
        $request->attributes->set('resolved_store', (object) ['id' => $storeId, 'legacy_store_id' => $storeId, 'store_hash' => $storeHash]);
        $this->app->instance('request', $request);

        return $this->app->make(ProductController::class)->importCSV($request);
    }

    private function rejected(string $storeHash, int $storeId, string $path): string
    {
        try {
            $this->upload($storeHash, $storeId, $path);
        } catch (ValidationException $e) {
            $this->assertSame(422, $e->status);

            return $e->errors()['file'][0];
        }
        $this->fail('The upload was not rejected.');
    }

    private function importFor(string $storeHash, string $progressKey): ProductImport
    {
        return new ProductImport(11, $progressKey, $this->dir . '/unused.xlsx', [], $storeHash, 11);
    }

    private function newImportFiles(): array
    {
        return array_values(array_diff(glob(storage_path('app/imports/*')) ?: [], $this->importsBefore));
    }

    private function workbook(int $rows, int $columns = 3, int $blankRows = 0): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(array_slice(['SKU', 'Name', 'Price', 'Brand', 'Weight'], 0, $columns), null, 'A1');
        $line = 2;
        for ($row = 1; $row <= $rows; $row++) {
            if ($blankRows > 0 && $row % $blankRows === 0) {
                $line++; // a blank row before this one
            }
            $sheet->fromArray(array_slice(['SKU-' . $row, 'Item ' . $row, $row * 2, 'Brand', 1.5], 0, $columns), null, 'A' . $line++);
        }

        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}

/** ProductImport with each row recorded as imported instead of written to the database. */
class RecordingProductImport extends ProductImport
{
    public function onRow(Row $row)
    {
        $record = \Closure::bind(fn (int $index) => $this->recordRow('imported', $index), $this, ProductImport::class);
        $record($row->getIndex());
    }
}
