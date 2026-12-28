<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\ProductController;
use App\Services\ProductLastImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * products-list?lastImported=1 on the real tenant schema.
 *
 * @group mysql
 */
class ProductListLastImportedTest extends MysqlIntegrationTestCase
{
    public function test_the_list_shows_the_last_import_and_combines_with_other_filters(): void
    {
        $this->travelTo('2026-12-24 10:00:00.100000');
        $first = ProductLastImport::newMark();
        $this->travelTo('2026-12-24 10:00:00.200000');
        $second = ProductLastImport::newMark();
        foreach ([['A', null, 1], ['B', $first, 1], ['C', $second, 1], ['D', $second, 0]] as [$sku, $mark, $visible]) {
            DB::table('products')->insert([
                'store_id' => 4, 'name' => $sku, 'sku' => $sku, 'price' => 1, 'visible_on_storefront' => $visible,
                'last_imported_at' => $mark, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertSame(['D', 'C'], $this->skus(['lastImported' => '1']));
        $this->assertSame(['D', 'C'], $this->skus(['lastImported' => 'true']));
        $this->assertSame(['C'], $this->skus(['lastImported' => '1', 'isVisible' => '1']));
        $this->assertSame(['D', 'C', 'B', 'A'], $this->skus([]));
        $this->assertSame(['D', 'C', 'B', 'A'], $this->skus(['lastImported' => '0']));
    }

    private function skus(array $query): array
    {
        $request = Request::create('/api/dashboard/products/products-list', 'GET', $query);
        $request->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => 4, 'store_hash' => 'store-abcdefghijkl']);
        $this->app->instance('request', $request);
        $response = app(ProductController::class)->index($request);
        $this->assertSame(200, $response->status(), $response->getContent());

        return array_column($response->getData(true)['data'], 'sku');
    }
}
