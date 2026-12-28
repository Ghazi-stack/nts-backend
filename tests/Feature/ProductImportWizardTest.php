<?php

namespace Tests\Feature;

use App\Exports\ProductExport;
use App\Http\Controllers\api\Admin\ProductImportController;
use App\Imports\ProductImport;
use App\Models\Product;
use App\Services\ProductImportLock;
use App\Services\ProductLastImport;
use App\Support\ProductImportFields;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * The BigCommerce-style import wizard: upload + options, field map, and the
 * mapped import itself (match by SKU then name, overwrite, ignore blanks,
 * categories), against an in-memory tenant database.
 */
class ProductImportWizardTest extends TestCase
{
    private const STORE_ID = 11;
    private const STORE_HASH = 'store-aaaaaaaaaaaa';

    private string $dir;
    private array $importsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'excel.transactions.handler' => 'null',
        ]);
        DB::purge('tenant');
        $this->createTenantTables();

        $this->dir = sys_get_temp_dir() . '/product-import-wizard-' . bin2hex(random_bytes(4));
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

    // ------------------------------------------------------------ mapping

    public function test_a_bigcommerce_export_maps_itself(): void
    {
        $map = ProductImportFields::autoMap([
            'Item Type', 'Product ID', 'Product Name', 'Product Type', 'Product Code/SKU', 'Brand Name',
            'Price', 'Retail Price', 'Category', 'Product Image File - 1', 'Product Image File - 2', 'Unknown',
        ]);

        $this->assertSame(0, $map['itemType']);
        $this->assertNull($map['productId'], 'Product ID is offered but never used to match.');
        $this->assertSame(2, $map['productName']);
        $this->assertSame(4, $map['productCodeSku']);
        $this->assertSame(6, $map['price']);
        $this->assertSame(7, $map['retailPrice']);
        $this->assertSame(8, $map['category']);
        $this->assertSame(9, $map['productImageFile1']);
        $this->assertSame(10, $map['productImageFile2']);
        $this->assertNotContains(11, $map);
    }

    public function test_our_bulk_edit_export_maps_back_with_the_bulk_edit_option(): void
    {
        $headings = (new ProductExport(self::STORE_ID))->headings();
        $bulk = ProductImportFields::autoMap($headings, true);

        $this->assertSame(array_search('Retail Price', $headings, true), $bulk['price']);
        $this->assertNull($bulk['retailPrice']);
        $this->assertSame(array_search('Code', $headings, true), $bulk['productCodeSku']);
        $this->assertSame(array_search('Name', $headings, true), $bulk['productName']);
        $this->assertSame(array_search('Category Details', $headings, true), $bulk['category']);
        $this->assertSame(array_search('Images', $headings, true), $bulk['productImages']);

        // Without the option "Retail Price" is the retail price, as in BigCommerce.
        $plain = ProductImportFields::autoMap($headings);
        $this->assertSame(array_search('Retail Price', $headings, true), $plain['retailPrice']);
        $this->assertNull($plain['price']);
    }

    // ------------------------------------------------------------- import

    public function test_new_rows_are_created_with_categories_and_brand(): void
    {
        $key = $this->import([
            ['Product Name', 'Product Code/SKU', 'Price', 'Category', 'Brand Name', 'Current Stock Level'],
            ['Blue Mug', 'mug-1', '9.50', 'Kitchen/Mugs;Shop All', 'Acme', '7'],
            ['Red Mug', 'MUG-2', '10', '', '', ''],
        ]);

        $progress = $this->progress($key);
        $this->assertSame('completed', $progress['status']);
        $this->assertSame([2, 2, 0], [$progress['imported'], $progress['created'], $progress['updated']]);

        $blue = $this->product('MUG-1');
        $this->assertSame('Blue Mug', $blue->name);
        $this->assertEquals(9.5, $blue->price);
        $this->assertSame(7, (int) $blue->current_stock);
        $this->assertSame('Acme', DB::connection('tenant')->table('brands')->where('id', $blue->brand_id)->value('name'));
        $this->assertEqualsCanonicalizing(['Mugs', 'Shop All'], $this->categoryNames($blue->id));
        $mugs = DB::connection('tenant')->table('categories')->where('name', 'Mugs')->first();
        $this->assertSame('Kitchen', DB::connection('tenant')->table('categories')->where('id', $mugs->parent_id)->value('name'));
        $this->assertSame((int) $mugs->id, (int) $blue->category_id);

        // A new product without categories goes to Uncategorized; no brand.
        $red = $this->product('MUG-2');
        $this->assertNull($red->brand_id);
        $this->assertSame(['Uncategorized'], $this->categoryNames($red->id));
        $this->assertSame('/red-mug', DB::connection('tenant')->table('product_seo')->where('product_id', $red->id)->value('product_url'));
    }

    public function test_without_overwrite_existing_products_are_skipped_by_sku_and_by_name(): void
    {
        $bySku = $this->existing('Old Name', 'SKU-1', 5);
        $byName = $this->existing('Teapot', null, 20);

        $key = $this->import([
            ['Product Name', 'Product Code/SKU', 'Price'],
            ['New Name', 'sku-1', '99'],
            ['Teapot', '', '99'],
            ['Brand New', 'SKU-3', '1'],
        ]);

        $progress = $this->progress($key);
        $this->assertSame('completed_with_errors', $progress['status']);
        $this->assertSame([1, 2, 1], [$progress['imported'], $progress['skipped'], $progress['created']]);
        $this->assertStringContainsString('this SKU already exists', $progress['errors'][0]['error']);
        $this->assertStringContainsString('this name already exists', $progress['errors'][1]['error']);
        $this->assertEquals(5, $this->find($bySku)->price);
        $this->assertEquals(20, $this->find($byName)->price);
    }

    public function test_overwrite_updates_only_mapped_fields_and_keeps_the_slug(): void
    {
        $id = $this->existing('Old Name', 'SKU-1', 5, ['current_stock' => 40, 'cost_price' => 2, 'slug' => 'old-name-abc']);
        DB::connection('tenant')->table('product_contents')->insert(['product_id' => $id, 'store_id' => self::STORE_ID, 'description' => 'Keep me']);

        $key = $this->import([
            ['Product Code/SKU', 'Product Name', 'Price'],
            ['SKU-1', 'New Name', '12.25'],
        ], ['overwriteExisting' => true]);

        $progress = $this->progress($key);
        $this->assertSame([1, 0, 1], [$progress['imported'], $progress['created'], $progress['updated']]);

        $product = $this->find($id);
        $this->assertSame('New Name', $product->name);
        $this->assertEquals(12.25, $product->price);
        $this->assertSame(40, (int) $product->current_stock, 'Unmapped fields are not touched.');
        $this->assertEquals(2, $product->cost_price);
        $this->assertSame('old-name-abc', $product->slug);
        $this->assertSame('Keep me', DB::connection('tenant')->table('product_contents')->where('product_id', $id)->value('description'));
        $this->assertSame(1, DB::connection('tenant')->table('products')->count());
    }

    public function test_a_product_matched_by_name_takes_the_rows_sku(): void
    {
        $id = $this->existing('Teapot', 'OLD-SKU', 20);

        $this->import([
            ['Product Name', 'Product Code/SKU', 'Price'],
            ['Teapot', 'NEW-SKU', '25'],
        ], ['overwriteExisting' => true]);

        $this->assertSame('NEW-SKU', $this->find($id)->sku);
        $this->assertEquals(25, $this->find($id)->price);
    }

    public function test_blank_values_are_kept_or_cleared_by_the_ignore_blank_option(): void
    {
        $kept = $this->existing('Kept', 'SKU-K', 30, ['current_stock' => 4]);
        $cleared = $this->existing('Cleared', 'SKU-C', 30, ['current_stock' => 4]);
        $rows = fn ($sku) => [['Product Code/SKU', 'Price', 'Current Stock Level'], [$sku, '', '']];

        $this->import($rows('SKU-K'), ['overwriteExisting' => true, 'ignoreBlankValues' => true]);
        $this->releaseLock();
        $this->import($rows('SKU-C'), ['overwriteExisting' => true, 'ignoreBlankValues' => false]);

        $this->assertEquals(30, $this->find($kept)->price);
        $this->assertSame(4, (int) $this->find($kept)->current_stock);
        $this->assertEquals(0, $this->find($cleared)->price);
        $this->assertSame(0, (int) $this->find($cleared)->current_stock);
    }

    /** The product list's "Last imported" view. */
    public function test_last_imported_is_the_products_of_the_most_recent_import(): void
    {
        $lastImported = function (): array {
            $query = Product::query()->where('store_id', self::STORE_ID);
            ProductLastImport::filter($query, self::STORE_ID);

            return $query->orderBy('sku')->pluck('sku')->all();
        };
        $header = ['Product Name', 'Product Code/SKU', 'Price'];

        // Before the migration imports work and nothing is listed.
        $this->import([$header, ['Zero', 'A-0', '1']]);
        $this->assertSame([], $lastImported());

        (require database_path('migrations/tenant/2026_12_24_000002_add_last_imported_at_to_products.php'))->up();
        $this->assertSame([], $lastImported());
        $this->existing('Never imported', 'OLD-1', 5);

        $this->import([$header, ['One', 'A-1', '1'], ['Two', 'A-2', '2']]);
        $this->assertSame(['A-1', 'A-2'], $lastImported());

        // Created and updated (even without a change) products; not failed rows.
        $this->import([$header, ['Two', 'A-2', '2'], ['Three', 'A-3', '3'], ['Bad', 'A-4', 'x']], ['overwriteExisting' => true]);
        $this->assertSame(['A-2', 'A-3'], $lastImported());

        // Every row skipped: the previous import stays the last one.
        $this->import([$header, ['One', 'A-1', '9']]);
        $this->assertSame(['A-2', 'A-3'], $lastImported());

        // Another store's import does not change this store's view.
        DB::connection('tenant')->table('products')->insert([
            'store_id' => 99, 'name' => 'Other', 'sku' => 'B-1', 'price' => 1, 'last_imported_at' => '2099-01-01 00:00:00.000000',
        ]);
        $this->assertSame(['A-2', 'A-3'], $lastImported());

        // The original header-based import (import-csv) counts too.
        $path = $this->csv([['Product Name', 'SKU', 'Price'], ['Four', 'A-4', '4']]);
        $key = 'import_progress_s' . self::STORE_ID . '_' . Str::uuid();
        Excel::import(new ProductImport(self::STORE_ID, $key, $path, [], null, self::STORE_ID), $path, null, \Maatwebsite\Excel\Excel::CSV);
        $this->assertSame(1, $this->progress($key)['imported'], json_encode($this->progress($key)));
        $this->assertSame(['A-4'], $lastImported());
        $this->assertArrayNotHasKey('last_imported_at', Product::query()->where('sku', 'A-4')->first()->toArray());
    }

    public function test_variant_rows_and_rows_without_name_or_sku_are_skipped(): void
    {
        $key = $this->import([
            ['Item Type', 'Product Name', 'Product Code/SKU', 'Price'],
            ['Product', 'Shirt', 'SHIRT', '10'],
            ['SKU', '[S]Size=Small', 'SHIRT-S', ''],
            ['Product', '', '', '5'],
            ['Product', '', 'ONLY-SKU', '5'],
        ]);

        $progress = $this->progress($key);
        $this->assertSame([1, 2, 1], [$progress['imported'], $progress['skipped'], $progress['failed']]);
        $errors = collect($progress['errors'])->pluck('error')->implode(' | ');
        $this->assertStringContainsString('Variant rows', $errors);
        $this->assertStringContainsString('Product Name is required', $errors);
    }

    public function test_an_invalid_number_fails_only_its_row(): void
    {
        $key = $this->import([
            ['Product Name', 'Product Code/SKU', 'Price'],
            ['Good', 'G-1', '1'],
            ['Bad', 'B-1', 'ten dollars'],
        ]);

        $progress = $this->progress($key);
        $this->assertSame('completed_with_errors', $progress['status']);
        $this->assertSame([1, 1], [$progress['imported'], $progress['failed']]);
        $this->assertStringContainsString('Price must be a number', $progress['errors'][0]['error']);
        $this->assertNull($this->product('B-1'));
    }

    public function test_a_fixed_category_is_used_when_categories_are_not_detected(): void
    {
        $category = DB::connection('tenant')->table('categories')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Imported', 'slug' => 'imported']);

        $this->import([
            ['Product Name', 'Product Code/SKU', 'Category'],
            ['Lamp', 'LAMP', 'Ignored/Path'],
        ], ['detectCategories' => false, 'categoryId' => $category]);

        $this->assertSame(['Imported'], $this->categoryNames($this->product('LAMP')->id));
        $this->assertSame(0, DB::connection('tenant')->table('categories')->where('name', 'Path')->count());
    }

    public function test_a_file_without_headings_and_another_separator(): void
    {
        $path = $this->dir . '/plain.csv';
        file_put_contents($path, "Desk;DESK-1;150\nChair;CHAIR-1;45\n");

        $key = $this->import($path, [
            'hasHeaders' => false, 'fieldSeparator' => ';',
            'fieldMap' => ['productName' => 0, 'productCodeSku' => 1, 'price' => 2],
        ]);

        $this->assertSame(2, $this->progress($key)['created']);
        $this->assertEquals(150, $this->product('DESK-1')->price);
        $this->assertSame('Chair', $this->product('CHAIR-1')->name);
    }

    // -------------------------------------------------------- the endpoints

    public function test_upload_returns_columns_and_a_suggested_map(): void
    {
        Queue::fake();
        $response = $this->endpoint('upload', $this->uploadRequest($this->csv([
            ['Product Name', 'Product Code/SKU', 'Price', 'Notes'],
            ['Mug', 'M-1', '3', 'x'],
            ['Cup', 'C-1', '4', ''],
        ]), ['overwriteExisting' => 'true', 'ignoreBlankValues' => 'false']));

        $body = $response->getData(true);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $body['totalRows']);
        $this->assertSame(['index' => 0, 'header' => 'Product Name', 'sample' => 'Mug'], $body['columns'][0]);
        $this->assertSame(0, $body['fieldMap']['productName']);
        $this->assertSame(1, $body['fieldMap']['productCodeSku']);
        $this->assertSame(2, $body['fieldMap']['price']);
        $this->assertTrue($body['options']['overwriteExisting']);
        $this->assertFalse($body['options']['ignoreBlankValues']);
        $this->assertTrue($body['options']['detectCategories']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $body['importId']);
    }

    public function test_start_queues_the_import_once_and_holds_the_store_lock(): void
    {
        Queue::fake();
        $upload = $this->endpoint('upload', $this->uploadRequest($this->csv([['Product Name', 'Price'], ['Mug', '3']])))->getData(true);

        $missing = $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['price' => 1]]));
        $this->assertStringContainsString('Match "Product Name" or "Product Code/SKU"', $missing['fieldMap'][0]);
        $outside = $this->rejected('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => ['productName' => 9]]));
        $this->assertArrayHasKey('fieldMap.productName', $outside);

        $started = $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]));
        $body = $started->getData(true);
        $this->assertSame(200, $started->getStatusCode());
        $this->assertSame(['progressKey', 'totalRows', 'status'], array_keys($body));
        $this->assertMatchesRegularExpression('/^import_progress_s11_[0-9a-f-]{36}$/', $body['progressKey']);
        $this->assertSame($body['progressKey'], ProductImportLock::holder(self::STORE_HASH));
        Queue::assertPushed(\Maatwebsite\Excel\Jobs\QueueImport::class, 1);

        // The upload is used up; a second upload waits for the running import.
        $this->assertSame(404, $this->endpoint('start', $this->jsonRequest(['importId' => $upload['importId'], 'fieldMap' => $upload['fieldMap']]))->getStatusCode());
        $second = $this->endpoint('upload', $this->uploadRequest($this->csv([['Product Name'], ['Cup']])))->getData(true);
        $this->assertSame(409, $this->endpoint('start', $this->jsonRequest(['importId' => $second['importId'], 'fieldMap' => $second['fieldMap']]))->getStatusCode());
    }

    public function test_a_fixed_category_must_belong_to_the_store(): void
    {
        Queue::fake();
        DB::connection('tenant')->table('categories')->insert(['id' => 500, 'store_id' => 99, 'name' => 'Other store', 'slug' => 'x']);

        $errors = $this->rejected('upload', $this->uploadRequest($this->csv([['Product Name'], ['Mug']]), [
            'detectCategories' => '0', 'categoryId' => '500',
        ]));

        $this->assertSame(['The selected category does not exist in this store.'], $errors['categoryId']);
    }

    // ------------------------------------------------------------ helpers

    /**
     * Runs the mapped import synchronously (sync queue: the real chunk jobs).
     *
     * @param  array|string  $rows  rows (first is the heading row) or a file path
     */
    private function import(array|string $rows, array $options = []): string
    {
        $path = is_string($rows) ? $rows : $this->csv($rows);
        $headings = is_string($rows) ? [] : $rows[0];
        $options += [
            'fieldMap' => ProductImportFields::autoMap($headings),
            'hasHeaders' => true,
            'overwriteExisting' => false,
            'ignoreBlankValues' => true,
            'detectCategories' => true,
            'categoryId' => null,
            'deleteExistingImages' => false,
        ];

        $key = 'import_progress_s' . self::STORE_ID . '_' . Str::uuid();
        Cache::put($key . '_total', count(file($path)) - ($options['hasHeaders'] ? 1 : 0), 600);
        ProductImportLock::acquire(self::STORE_HASH, $key);

        config(['queue.default' => 'sync']);
        $this->app->forgetInstance('queue');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('queue');
        // No store hash: the in-memory tenant is already connected.
        Excel::import(new ProductImport(self::STORE_ID, $key, $path, [], null, self::STORE_ID, $options), $path, null, \Maatwebsite\Excel\Excel::CSV);

        return $key;
    }

    private function releaseLock(): void
    {
        Cache::forget(ProductImportLock::key(self::STORE_HASH));
    }

    private function progress(string $key): array
    {
        $progress = Cache::get($key);
        $progress['errors'] = Cache::get($key . '_errors', []);

        return $progress;
    }

    private function csv(array $rows): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4)) . '.csv';
        $handle = fopen($path, 'w');
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);

        return $path;
    }

    private function uploadRequest(string $path, array $fields = []): Request
    {
        return $this->bind(Request::create('/api/dashboard/products/import/upload', 'POST', $fields, [], [
            'file' => new UploadedFile($path, 'products.csv', 'text/csv', null, true),
        ]));
    }

    private function jsonRequest(array $body): Request
    {
        return $this->bind(Request::create('/api/dashboard/products/import/start', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)));
    }

    private function bind(Request $request): Request
    {
        $request->attributes->set('store_hash', self::STORE_HASH);
        $request->attributes->set('resolved_store', (object) ['id' => self::STORE_ID, 'legacy_store_id' => self::STORE_ID, 'store_hash' => self::STORE_HASH]);
        $this->app->instance('request', $request);

        return $request;
    }

    private function endpoint(string $method, Request $request)
    {
        return $this->app->make(ProductImportController::class)->{$method}($request);
    }

    private function rejected(string $method, Request $request): array
    {
        try {
            $this->endpoint($method, $request);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('The request was not rejected.');
    }

    private function existing(string $name, ?string $sku, float $price, array $extra = []): int
    {
        return DB::connection('tenant')->table('products')->insertGetId($extra + [
            'store_id' => self::STORE_ID, 'name' => $name, 'sku' => $sku, 'price' => $price,
            'slug' => Str::slug($name) . '-' . Str::random(4),
        ]);
    }

    private function product(string $sku): ?object
    {
        return DB::connection('tenant')->table('products')->where('store_id', self::STORE_ID)->where('sku', $sku)->first();
    }

    private function find(int $id): object
    {
        return DB::connection('tenant')->table('products')->find($id);
    }

    private function categoryNames(int $productId): array
    {
        return DB::connection('tenant')->table('category_product')
            ->join('categories', 'categories.id', '=', 'category_product.category_id')
            ->where('product_id', $productId)->pluck('categories.name')->all();
    }

    private function createTenantTables(): void
    {
        $tenant = Schema::connection('tenant');
        $tenant->create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('sku')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('retail_price', 10, 2)->nullable();
            $table->decimal('msrp', 10, 2)->nullable();
            $table->decimal('cost_price', 10, 2)->nullable();
            $table->decimal('sale_price', 10, 2)->nullable();
            $table->decimal('fixed_shipping_cost', 10, 2)->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('condition')->nullable();
            $table->text('dimensions')->nullable();
            $table->boolean('track_inventory')->default(false);
            $table->integer('current_stock')->default(0);
            $table->integer('low_stock')->default(0);
            $table->boolean('visible_on_storefront')->default(true);
            $table->boolean('free_shipping')->default(false);
            $table->text('custom_fields')->nullable();
            $table->boolean('show_condition')->default(true);
            $table->integer('sort_order')->default(0);
            $table->text('search_keywords')->nullable();
            $table->string('product_type')->default('physical');
            $table->string('item_type')->nullable();
            $table->string('option_set')->nullable();
            $table->string('option_set_align')->nullable();
            $table->boolean('allow_purchase')->default(true);
            $table->boolean('stop_processing_rules')->default(false);
            $table->string('tax_class')->nullable();
            $table->string('tax_provider_code')->nullable();
            $table->string('purchasability_status')->default('available');
            $table->integer('min_purchase_quantity')->nullable();
            $table->integer('max_purchase_quantity')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'sku']);
        });
        $tenant->create('brands', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });
        $tenant->create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->timestamps();
        });
        $tenant->create('category_product', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->timestamps();
        });
        foreach (['product_extra', 'product_contents', 'product_identifiers', 'product_seo'] as $name) {
            $tenant->create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->unsignedBigInteger('store_id')->nullable();
                $table->unsignedBigInteger('product_id');
                $columns = [
                    'product_extra' => ['retail_price', 'distributor_name', 'distributor_sku', 'event_date_required', 'gps_gender', 'gps_age_group', 'gps_enabled', 'myob_asset_acct', 'myob_income_acct', 'myob_expense_acct'],
                    'product_contents' => ['description', 'warranty', 'availability_text', 'template_layout'],
                    'product_identifiers' => ['mpn', 'upc', 'gtin', 'bpn'],
                    'product_seo' => ['page_title', 'product_url', 'meta_description', 'meta_keywords', 'redirect_old_url'],
                ][$name];
                foreach ($columns as $column) {
                    $table->text($column)->nullable();
                }
                $table->timestamps();
            });
        }
        $tenant->create('product_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->string('path');
            $table->string('url')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->text('alt_text')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });
        $tenant->create('url_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('entity_type')->nullable();
            $table->string('custom_format')->nullable();
            $table->timestamps();
        });
    }
}
