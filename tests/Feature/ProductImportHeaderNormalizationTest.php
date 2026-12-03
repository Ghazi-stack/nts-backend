<?php

namespace Tests\Feature;

use App\Imports\ProductImport;
use Illuminate\Support\Facades\Cache;
use ReflectionClass;
use Tests\TestCase;

class ProductImportHeaderNormalizationTest extends TestCase
{
    public function test_product_code_sku_header_variants_resolve_to_the_same_field(): void
    {
        $import = (new ReflectionClass(ProductImport::class))->newInstanceWithoutConstructor();
        $normalize = new \ReflectionMethod(ProductImport::class, 'normalizeKey');
        $normalize->setAccessible(true);
        $getField = new \ReflectionMethod(ProductImport::class, 'getField');
        $getField->setAccessible(true);

        $canonical = $normalize->invoke($import, 'Product Code/SKU');
        $this->assertSame($canonical, $normalize->invoke($import, 'product_code_sku'));
        $this->assertSame($canonical, $normalize->invoke($import, 'Product Code - SKU'));

        $row = [$canonical => ' ABC-123 '];
        $this->assertSame(' ABC-123 ', $getField->invoke($import, $row, [
            'product code/sku', 'product code / sku', 'product code sku', 'sku',
        ]));

        $ignored = new \ReflectionProperty(ProductImport::class, 'ignoredFields');
        $ignored->setAccessible(true);
        $ignored->setValue($import, [$normalize->invoke($import, 'Product Code/SKU')]);
        $this->assertNull($getField->invoke($import, $row, ['product_code_sku']));
    }

    public function test_retried_import_row_progress_uses_the_latest_row_outcome_once(): void
    {
        $import = (new ReflectionClass(ProductImport::class))->newInstanceWithoutConstructor();
        $progressKey = new \ReflectionProperty(ProductImport::class, 'progressKey');
        $progressKey->setAccessible(true);
        $progressKey->setValue($import, 'test_product_import_retry');
        $recordRow = new \ReflectionMethod(ProductImport::class, 'recordRow');
        $recordRow->setAccessible(true);

        foreach (['count', 'imported', 'failed', 'skipped'] as $counter) {
            Cache::put('test_product_import_retry_' . $counter, 0, 60);
        }
        Cache::put('test_product_import_retry_errors', [], 60);
        $recordRow->invoke($import, 'failed', 7, 'temporary database failure');
        $recordRow->invoke($import, 'imported', 7);
        $recordRow->invoke($import, 'imported', 7);

        $this->assertSame(1, Cache::get('test_product_import_retry_count'));
        $this->assertSame(1, Cache::get('test_product_import_retry_imported'));
        $this->assertSame(0, Cache::get('test_product_import_retry_failed'));
        $this->assertSame([], Cache::get('test_product_import_retry_errors'));
    }
}
