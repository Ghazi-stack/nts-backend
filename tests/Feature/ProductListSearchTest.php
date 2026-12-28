<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\ProductController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Dashboard > Products list (ProductController::index): search, every
 * filter and sort, on sqlite in-memory.
 *
 * Products of store 10:
 *  1 Blue Shirt  SH-100  brand Nike   cat Clothes  price 50   stock 0   low 5  featured  free ship  visible   sold 10  keywords "summer cotton"
 *  2 Red Hat     HT-200  brand Adidas cat Hats     price 20   stock 3   low 5            -          visible   sold 50
 *  3 green shoe  SH-300  brand Nike   cat Shoes    price 120  stock 40  low 5  featured  -          hidden    sold 0
 *  4 Watch       WT-400  no brand     cat Clothes  price 300  stock 10  low 2            free ship  visible   sold 5
 * Never listed: product 5 of another store.
 */
class ProductListSearchTest extends TestCase
{
    private const STORE_ID = 10;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        $s = Schema::connection('tenant');
        $s->create('products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('brand_id')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            foreach (['name', 'slug', 'sku', 'search_keywords', 'purchasability_status', 'item_type'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['price', 'msrp', 'sale_price', 'cost_price', 'fixed_shipping_cost'] as $c) {
                $t->decimal($c, 12, 2)->nullable();
            }
            foreach (['current_stock', 'low_stock', 'sold_count', 'quantity', 'min_purchase_quantity', 'max_purchase_quantity'] as $c) {
                $t->integer($c)->nullable();
            }
            foreach (['call_pricing', 'is_featured', 'free_shipping', 'track_inventory', 'allow_purchase', 'visible_on_storefront', 'is_redirect', 'is_duplicate'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->text('dimensions')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('brands', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        $s->create('categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        $s->create('category_product', function (Blueprint $t) {
            $t->unsignedBigInteger('category_id');
            $t->unsignedBigInteger('product_id');
        });
        $s->create('product_images', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->string('path')->nullable();
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
        });
        $s->create('product_seo', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            foreach (['page_title', 'product_url', 'meta_description'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });

        $db = DB::connection('tenant');
        $db->table('brands')->insert([['id' => 1, 'name' => 'Nike'], ['id' => 2, 'name' => 'Adidas']]);
        $db->table('categories')->insert([['id' => 1, 'name' => 'Clothes'], ['id' => 2, 'name' => 'Hats'], ['id' => 3, 'name' => 'Shoes']]);

        $products = [
            // id, store, name, sku, brand, price, stock, low, featured, free, visible, sold, keywords
            [1, self::STORE_ID, 'Blue Shirt', 'SH-100', 1, 50, 0, 5, true, true, true, 10, 'summer cotton'],
            [2, self::STORE_ID, 'Red Hat', 'HT-200', 2, 20, 3, 5, false, false, true, 50, null],
            [3, self::STORE_ID, 'green shoe', 'SH-300', 1, 120, 40, 5, true, false, false, 0, null],
            [4, self::STORE_ID, 'Watch', 'WT-400', null, 300, 10, 2, false, true, true, 5, null],
            [5, 99, 'Blue Shirt', 'SH-100', 1, 50, 0, 5, true, true, true, 10, null],
        ];
        foreach ($products as [$id, $store, $name, $sku, $brand, $price, $stock, $low, $featured, $free, $visible, $sold, $keywords]) {
            $db->table('products')->insert([
                'id' => $id, 'store_id' => $store, 'name' => $name, 'sku' => $sku, 'brand_id' => $brand, 'price' => $price,
                'current_stock' => $stock, 'low_stock' => $low, 'is_featured' => $featured, 'free_shipping' => $free,
                'visible_on_storefront' => $visible, 'sold_count' => $sold, 'search_keywords' => $keywords,
                'quantity' => $stock, 'dimensions' => json_encode(['weight' => $id * 1.5, 'width' => 10, 'height' => 20, 'depth' => 5]),
            ]);
        }
        $db->table('category_product')->insert([
            ['category_id' => 1, 'product_id' => 1], ['category_id' => 2, 'product_id' => 2],
            ['category_id' => 3, 'product_id' => 3], ['category_id' => 1, 'product_id' => 4],
            ['category_id' => 1, 'product_id' => 5],
        ]);

        request()->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE_ID]);
    }

    private function list(array $query = []): array
    {
        $response = app(ProductController::class)->index(Request::create('/', 'GET', $query));
        $data = $response->getData(true);
        $this->assertSame(200, $response->getStatusCode(), json_encode($data));

        return $data;
    }

    private function ids(array $query = []): array
    {
        return array_column($this->list($query)['data'], 'id');
    }

    public function test_without_filters_lists_the_stores_products_newest_first(): void
    {
        $this->assertSame([4, 3, 2, 1], $this->ids());
    }

    public function test_search_by_name_and_sku(): void
    {
        $this->assertSame([1], $this->ids(['search' => 'shirt']));
        $this->assertSame([3, 1], $this->ids(['search' => 'SH-']));
        $this->assertSame([2], $this->ids(['search' => 'ht-200']));
        $this->assertSame([], $this->ids(['search' => 'nothing']));
    }

    public function test_search_keywords_also_finds_keywords_and_brand(): void
    {
        $this->assertSame([1], $this->ids(['searchKeywords' => 'cotton']));
        $this->assertSame([3, 1], $this->ids(['searchKeywords' => 'nike']));
        $this->assertSame([4], $this->ids(['searchKeywords' => 'watch']));
    }

    public function test_featured_free_shipping_and_visibility(): void
    {
        $this->assertSame([3, 1], $this->ids(['isFeatured' => 'true']));
        $this->assertSame([4, 2], $this->ids(['isFeatured' => 'false']));
        $this->assertSame([4, 1], $this->ids(['freeShipping' => 'true']));
        $this->assertSame([3, 2], $this->ids(['freeShipping' => 'false']));
        $this->assertSame([4, 3, 2, 1], $this->ids(['freeShipping' => 'no_preference']));
        $this->assertSame([3], $this->ids(['isVisible' => 'false']));
        $this->assertSame([4, 2, 1], $this->ids(['isVisible' => 'true']));
    }

    public function test_stock_filters(): void
    {
        $this->assertSame([1], $this->ids(['outOfStock' => 'true']));
        $this->assertSame([2], $this->ids(['inventoryLow' => 'true']));
        $this->assertSame([4, 3, 2, 1], $this->ids(['outOfStock' => 'false']));
        $this->assertSame([4, 2], $this->ids(['inventoryMin' => 1, 'inventoryMax' => 10]));
    }

    public function test_brand_and_category_filters(): void
    {
        $this->assertSame([3, 1], $this->ids(['brandId' => 1]));
        $this->assertSame([4, 1], $this->ids(['categoryIds' => 1]));
        $this->assertSame([3, 2], $this->ids(['categoryIds' => [2, 3]]));
    }

    public function test_price_and_sold_ranges(): void
    {
        $this->assertSame([3, 1], $this->ids(['priceMin' => 50, 'priceMax' => 120]));
        $this->assertSame([4], $this->ids(['priceMin' => 200]));
        $this->assertSame([2, 1], $this->ids(['soldMin' => 10]));
        $this->assertSame([4, 3], $this->ids(['soldMax' => 5]));
    }

    public function test_filters_combine(): void
    {
        $this->assertSame([1], $this->ids(['search' => 'SH-', 'isFeatured' => 'true', 'freeShipping' => 'true']));
        $this->assertSame([3], $this->ids(['brandId' => 1, 'isVisible' => 'false', 'priceMin' => 100]));
        $this->assertSame([], $this->ids(['categoryIds' => 2, 'brandId' => 1]));
    }

    public function test_sorting(): void
    {
        // Names compare without case: "green shoe" between "Blue" and "Red".
        $this->assertSame([1, 3, 2, 4], $this->ids(['sortBy' => 'name', 'sortOrder' => 'asc']));
        $this->assertSame([2, 1, 3, 4], $this->ids(['sortBy' => 'sku', 'sortOrder' => 'asc']));
        $this->assertSame([4, 3, 1, 2], $this->ids(['sortBy' => 'price', 'sortDirection' => 'desc']));
        $this->assertSame([1, 2, 4, 3], $this->ids(['sortBy' => 'currentStock', 'sortOrder' => 'asc']));
        $this->assertSame([1, 2, 3, 4], $this->ids(['sortBy' => 'id', 'sortOrder' => 'asc']));
    }

    public function test_pagination(): void
    {
        $data = $this->list(['pageSize' => 3, 'page' => 2]);

        $this->assertSame([1], array_column($data['data'], 'id'));
        $this->assertSame(4, $data['pagination']['total']);
        $this->assertSame(2, $data['pagination']['lastPage']);
    }

    public function test_the_list_shows_the_products_dimensions_and_quantity(): void
    {
        $watch = collect($this->list(['search' => 'Watch'])['data'])->firstWhere('id', 4);

        $this->assertEquals(6, $watch['dimensions']['weight']);
        $this->assertEquals(10, $watch['dimensions']['width']);
        $this->assertSame(10, $watch['quantity']);
    }
}
