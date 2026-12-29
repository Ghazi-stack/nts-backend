<?php

namespace Tests\Feature\Mysql;

use App\Services\TenantCredentialResolver;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Performance issues sheet (PRF-003, PRF-004): fewer queries per call with
 * the same responses.
 *
 * @group mysql
 */
class StorefrontPerformanceTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const HEADERS = ['X-Store-Hash' => 'store-abcdefghijkl'];

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);
    }

    public function test_the_category_tree_is_complete_and_its_queries_do_not_grow_with_its_depth(): void
    {
        $electronics = $this->category('Electronics');
        $phones = $this->category('Phones', $electronics);
        $cases = $this->category('Cases', $phones);
        $hidden = $this->category('Hidden', $electronics, false);
        $this->category('Under hidden', $hidden);
        $this->category('Books');
        $this->product('A', [$electronics, $phones]);
        $this->product('B', [$phones, $cases]);
        $this->product('C', [$cases]);

        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            // Not counted: the store's "group for guests" lookup (customer
            // groups category access), one query whatever the tree's depth,
            // cached after the first request.
            $isGuestGroupLookup = str_contains($query->sql, 'customer_groups');
            $queries += $query->connectionName === 'tenant' && !$isGuestGroupLookup ? 1 : 0;
        });
        $tree = $this->getJson('/api/web/categories/get-categories', self::HEADERS)->assertOk()->json('data');
        $this->assertSame(3, $queries);

        $this->assertSame(['Electronics', 'Books'], array_column($tree, 'name'));
        $this->assertSame([1, 5, 4], [$tree[0]['direct_products'], $tree[0]['total_products'], $tree[0]['in_subcategories']]);
        $this->assertSame(['Phones'], array_column($tree[0]['subcategories'], 'name'), 'Hidden categories and their children are left out.');
        $phonesNode = $tree[0]['subcategories'][0];
        $this->assertSame([2, 4, $electronics], [$phonesNode['direct_products'], $phonesNode['total_products'], $phonesNode['parent_id']]);
        $this->assertSame(['Cases'], array_column($phonesNode['subcategories'], 'name'));
        $this->assertSame([], $phonesNode['subcategories'][0]['subcategories']);
        $this->assertSame([], $tree[1]['subcategories']);

        // Never cached: a change shows on the next call.
        DB::table('categories')->where('id', $hidden)->update(['is_visible' => true]);
        $tree = $this->getJson('/api/web/categories/get-categories', self::HEADERS)->json('data');
        $this->assertSame(['Phones', 'Hidden'], array_column($tree[0]['subcategories'], 'name'));
    }

    public function test_browsers_may_reuse_the_preflight_answer(): void
    {
        $this->call('OPTIONS', '/api/web/currencies', [], [], [], [
            'HTTP_ORIGIN' => 'https://alpha.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-store-hash',
        ])->assertNoContent()->assertHeader('Access-Control-Max-Age', '7200');
    }

    private function category(string $name, ?int $parentId = null, bool $visible = true): int
    {
        return DB::table('categories')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => $name, 'slug' => '/' . strtolower(str_replace(' ', '-', $name)),
            'parent_id' => $parentId, 'is_visible' => $visible, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function product(string $sku, array $categoryIds): void
    {
        $id = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => $sku, 'sku' => $sku, 'slug' => strtolower($sku), 'price' => 10,
            'visible_on_storefront' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($categoryIds as $categoryId) {
            DB::table('category_product')->insert(['product_id' => $id, 'category_id' => $categoryId]);
        }
    }
}
