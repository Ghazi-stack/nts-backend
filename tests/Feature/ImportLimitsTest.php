<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\CustomerController;
use App\Http\Controllers\api\Admin\OrderTrackingImportController;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Customer and tracking-number imports load the whole file in the request;
 * oversized files are refused before Excel::import() runs (IC-04).
 */
class ImportLimitsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/import-limits-' . bin2hex(random_bytes(4));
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

    public function test_customer_import_refuses_too_many_rows_before_loading(): void
    {
        config(['imports.customers.maxRows' => 2]);
        Excel::shouldReceive('import')->never();

        $response = $this->app->make(CustomerController::class)->importCSV(
            $this->request('/api/admin/customers/import', $this->csv("email,first_name\na@x.test,A\nb@x.test,B\n0,\nc@x.test,C\n"))
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['error' => 'The file has 3 rows. Customer imports can take at most 2 rows per file: split it into smaller files and import them one after another.'], $response->getData(true));
    }

    public function test_customer_import_refuses_an_oversized_file(): void
    {
        config(['imports.customers.maxFileSizeKb' => 1]);
        Excel::shouldReceive('import')->never();

        $response = $this->app->make(CustomerController::class)->importCSV(
            $this->request('/api/admin/customers/import', $this->csv("email\n" . str_repeat("someone@example.test\n", 100)))
        );

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['error' => 'Customer import files can be at most 1 KB.'], $response->getData(true));
    }

    public function test_customer_import_within_limits_still_runs(): void
    {
        Excel::shouldReceive('import')->once();

        $response = $this->app->make(CustomerController::class)->importCSV(
            $this->request('/api/admin/customers/import', $this->csv("email,first_name\na@x.test,A\n"))
        );

        $this->assertSame(['status' => true, 'message' => 'Customers imported successfully.'], $response->getData(true));
    }

    public function test_tracking_import_refuses_too_many_columns_with_its_separator(): void
    {
        config(['imports.tracking.maxColumns' => 3]);
        Excel::shouldReceive('import')->never();

        try {
            $this->app->make(OrderTrackingImportController::class)->import(
                $this->request('/api/admin/orders/tracking/import', $this->csv("orderNumber;trackingNumber;carrier;note\n1;T1;UPS;x\n"), ['separator' => ';'])
            );
            $this->fail('The upload was not rejected.');
        } catch (ValidationException $e) {
            $this->assertSame(['file' => ['The file has 4 columns. Tracking number imports can take at most 3 columns: remove the columns you do not need.']], $e->errors());
        }
    }

    private function request(string $uri, string $path, array $input = []): Request
    {
        $request = Request::create($uri, 'POST', $input, [], [
            'file' => new UploadedFile($path, 'upload.csv', 'text/csv', null, true),
        ]);
        $request->attributes->set('resolved_store', (object) ['id' => 11, 'legacy_store_id' => 11, 'store_hash' => 'store-aaaaaaaaaaaa']);
        $this->app->instance('request', $request);

        return $request;
    }

    private function csv(string $contents): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.csv';
        file_put_contents($path, $contents);

        return $path;
    }
}
