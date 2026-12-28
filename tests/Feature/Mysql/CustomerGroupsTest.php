<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\CustomerController;
use App\Http\Controllers\api\Admin\CustomerGroupController;
use App\Http\Controllers\api\Admin\PriceListController;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Customers > Customer Groups, like BigCommerce: the groups themselves,
 * customers in them, the default group and the group for guests, group
 * discounts (product > category > store-wide) and the group's price list.
 *
 * @group mysql
 */
class CustomerGroupsTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const HEADERS = ['X-Store-Hash' => 'store-abcdefghijkl', 'X-Session-ID' => 'guest-groups'];

    private object $store;
    private int $usd;
    private int $shirt;   // 20.00, in Clothes > Shirts
    private int $hat;     // 10.00, sale 8.00, no category
    private int $clothes;
    private int $shirts;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['mail.admin_notification_address' => null]);
        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($this->store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $this->usd = DB::table('currencies')->insertGetId(['store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$',
            'exchange_rate' => 1, 'decimal_places' => 2, 'enabled' => true, 'is_default' => true, 'is_transactional' => true] + $stamps);
        DB::table('store_settings')->insert(['store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001'])] + $stamps);

        $this->shirt = $this->product('SHIRT', ['price' => 20]);
        $this->hat = $this->product('HAT', ['price' => 10, 'sale_price' => 8]);
        $this->clothes = DB::table('categories')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Clothes', 'slug' => 'clothes', 'parent_id' => null] + $stamps);
        $this->shirts = DB::table('categories')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Shirts', 'slug' => 'shirts', 'parent_id' => $this->clothes] + $stamps);
        DB::table('category_product')->insert(['category_id' => $this->shirts, 'product_id' => $this->shirt]);
    }

    // ------------------------------------------------------------ the groups

    public function test_groups_are_created_listed_and_validated(): void
    {
        $created = $this->save(['name' => 'Wholesale', 'isDefault' => true, 'discountRules' => [['type' => 'all', 'method' => 'percent', 'amount' => 10]]]);
        $this->assertSame(201, $created->status(), $created->getContent());
        $wholesale = $created->getData(true)['data'];
        $this->assertSame(['Wholesale', true, false, 'all'], [$wholesale['name'], $wholesale['isDefault'], $wholesale['isGroupForGuests'], $wholesale['categoryAccess']['type']]);
        $this->assertEquals([['type' => 'all', 'method' => 'percent', 'amount' => 10]], $wholesale['discountRules']);

        // Only one default group, as in BigCommerce.
        $vip = $this->save(['name' => 'VIP', 'isDefault' => true])->getData(true)['data'];
        $this->assertFalse((bool) DB::table('customer_groups')->where('id', $wholesale['id'])->value('is_default'));
        $this->assertTrue($vip['isDefault']);

        $this->assertInvalid(['name' => ' wholesale '], 'name');
        $this->assertInvalid(['name' => 'X', 'discountRules' => [['type' => 'all', 'method' => 'percent', 'amount' => 150]]], 'discountRules.0.amount');
        $this->assertInvalid(['name' => 'X', 'discountRules' => [['type' => 'all', 'method' => 'percent', 'amount' => 5], ['type' => 'all', 'method' => 'fixed', 'amount' => 1]]], 'discountRules.1.type');
        $this->assertInvalid(['name' => 'X', 'discountRules' => [['type' => 'category', 'method' => 'percent', 'amount' => 5, 'categoryId' => 999999]]], 'discountRules.0.categoryId');
        $this->assertInvalid(['name' => 'X', 'discountRules' => [['type' => 'product', 'method' => 'price', 'amount' => 5]]], 'discountRules.0.productId');
        $this->assertInvalid(['name' => 'X', 'categoryAccess' => ['type' => 'specific', 'categories' => []]], 'categoryAccess.categories');
        $this->assertInvalid(['name' => 'X', 'priceListId' => 999999], 'priceListId');

        $this->customer('a@example.test', 'wholesale');
        $this->customer('b@example.test', 'Wholesale');
        $list = app(CustomerGroupController::class)->index($this->request(['search' => 'whole'], 'GET'))->getData(true);
        $this->assertSame(['Wholesale'], array_column($list['data'], 'name'));
        $this->assertSame(2, $list['data'][0]['customerCount']);

        $customers = app(CustomerController::class)->index($this->request(['customerGroupId' => $wholesale['id']], 'GET'))->getData(true);
        $this->assertCount(2, $customers['data']['data'] ?? $customers['data']);
    }

    public function test_a_renamed_group_keeps_its_customers_and_price_list_and_a_deleted_one_frees_them(): void
    {
        $listId = $this->priceList('Trade');
        $group = $this->save(['name' => 'Trade buyers', 'priceListId' => $listId])->getData(true)['data'];
        $this->assertSame($listId, $group['priceListId']);
        $customer = $this->customer('a@example.test', 'Trade buyers');
        $promotion = DB::table('promotions')->insertGetId(['store_id' => self::STORE_ID, 'type' => 'automatic', 'name' => 'Trade 5%',
            'targeting' => json_encode(['customerGroups' => ['mode' => 'include', 'groups' => ['VIP', 'trade buyers']]]), 'created_at' => now(), 'updated_at' => now()]);

        $renamed = $this->save(['name' => 'Trade'], $group['id'])->getData(true)['data'];
        $this->assertSame(['Trade', $listId, 1], [$renamed['name'], $renamed['priceListId'], $renamed['customerCount']]);
        $this->assertSame('Trade', DB::table('customers')->where('id', $customer)->value('customer_group'));
        $this->assertSame('Trade', DB::table('price_list_assignments')->where('price_list_id', $listId)->value('customer_group'));
        $groupsOf = fn () => json_decode(DB::table('promotions')->where('id', $promotion)->value('targeting'), true)['customerGroups']['groups'];
        $this->assertSame(['VIP', 'Trade'], $groupsOf());

        $deleted = app(CustomerGroupController::class)->destroy($this->request([], 'DELETE'), $group['id']);
        $this->assertSame(200, $deleted->status());
        $this->assertNull(DB::table('customers')->where('id', $customer)->value('customer_group'), 'The customer stays, without a group.');
        $this->assertSame(1, DB::table('customers')->where('id', $customer)->count());
        $this->assertSame(0, DB::table('price_list_assignments')->where('customer_group', 'Trade')->count());
        $this->assertSame(0, DB::table('customer_groups')->count());
        $this->assertSame(['VIP'], $groupsOf(), 'A deleted group leaves the promotions that targeted it.');
    }

    public function test_the_migration_adds_every_group_name_already_in_use(): void
    {
        $this->customer('a@example.test', 'Retail');
        $this->customer('b@example.test', 'retail ');
        DB::table('customer_groups')->delete();
        (require base_path('database/migrations/tenant/2026_12_28_000002_create_customer_groups_table.php'))->up();
        $this->assertSame(['Retail'], DB::table('customer_groups')->pluck('name')->all());
    }

    public function test_customers_are_put_in_groups_from_the_dashboard(): void
    {
        $default = $this->save(['name' => 'Retail', 'isDefault' => true])->getData(true)['data'];
        $vip = $this->save(['name' => 'VIP'])->getData(true)['data'];
        $customers = app(CustomerController::class);

        // New customer without a group: the default group.
        $response = $customers->store($this->request(['firstName' => 'A', 'lastName' => 'B', 'email' => 'new@example.test']));
        $this->assertSame(201, $response->status(), $response->getContent());
        $this->assertSame(['Retail', $default['id']], [$response->getData(true)['data']['customerGroup'], $response->getData(true)['data']['customerGroupId']]);

        // Chosen from the dropdown, or "no group".
        $id = $customers->store($this->request(['firstName' => 'C', 'email' => 'vip@example.test', 'customerGroupId' => $vip['id']]))->getData(true)['data']['id'];
        $this->assertSame('VIP', DB::table('customers')->where('id', $id)->value('customer_group'));
        $customers->update($this->request(['customerGroupId' => null], 'PUT'), $id);
        $this->assertNull(DB::table('customers')->where('id', $id)->value('customer_group'));
        $this->assertSame(422, $customers->update($this->request(['customerGroupId' => 999999], 'PUT'), $id)->status());

        // A name, as before: it becomes a group too.
        $customers->update($this->request(['customerGroup' => 'Partners'], 'PUT'), $id);
        $this->assertTrue(DB::table('customer_groups')->where('name', 'Partners')->exists());
    }

    // ------------------------------------------------------------- pricing

    public function test_group_discounts_follow_bigcommerce_priority(): void
    {
        $this->save(['name' => 'Wholesale', 'discountRules' => [
            ['type' => 'all', 'method' => 'percent', 'amount' => 10],
            ['type' => 'category', 'method' => 'fixed', 'amount' => 5, 'categoryId' => $this->clothes], // covers Shirts
        ]]);
        $this->assertSame(2800, $this->calculate([[$this->shirt, 1], [$this->hat, 1]])['amount'], 'Not for guests (shirt 20 + hat on sale 8).');

        $this->signIn('wholesale');
        // Shirt 20 - 5 (category of a parent category) = 15; hat on sale 8 - 10% = 7.20.
        $this->assertSame(2220, $this->calculate([[$this->shirt, 1], [$this->hat, 1]])['amount']);
        $page = $this->getJson('/api/web/products/get-product/SHIRT', self::HEADERS)->assertOk()->json();
        $product = $page['data'] ?? $page['product'] ?? $page;
        $this->assertEquals(15, $product['calculatedPrice'] ?? $product['price'], json_encode($page));

        // A product rule wins over the category and store-wide rules.
        $groupId = DB::table('customer_groups')->value('id');
        $this->save(['discountRules' => [
            ['type' => 'all', 'method' => 'percent', 'amount' => 10],
            ['type' => 'category', 'method' => 'fixed', 'amount' => 5, 'categoryId' => $this->clothes, 'includeSubcategories' => false],
            ['type' => 'product', 'method' => 'price', 'amount' => 12, 'productId' => $this->hat],
        ]], $groupId);
        // Shirt: the category rule no longer covers Shirts, so 10% = 18; hat fixed price 12.
        $this->assertSame(3000, $this->calculate([[$this->shirt, 1], [$this->hat, 1]])['amount']);
    }

    public function test_the_group_for_guests_prices_shoppers_who_are_not_signed_in(): void
    {
        $this->save(['name' => 'Guests', 'isGroupForGuests' => true, 'discountRules' => [['type' => 'all', 'method' => 'percent', 'amount' => 50]]]);
        $this->assertSame(1000, $this->calculate([[$this->shirt, 1]])['amount']);
        $this->signIn('');
        $this->assertSame(2000, $this->calculate([[$this->shirt, 1]])['amount'], 'A customer without a group pays the catalog price.');
    }

    public function test_a_price_list_replaces_the_group_discount(): void
    {
        $listId = $this->priceList('Trade');
        app(PriceListController::class)->saveRecords($this->request(['records' => [['productId' => $this->shirt, 'price' => 17]]]), $listId);
        $this->save(['name' => 'Trade', 'priceListId' => $listId, 'discountRules' => [['type' => 'all', 'method' => 'percent', 'amount' => 50]]]);
        $this->signIn('Trade');
        // Shirt from the price list (17), hat with the group discount (8 * 50% = 4).
        $this->assertSame(2100, $this->calculate([[$this->shirt, 1], [$this->hat, 1]])['amount']);
    }

    // ------------------------------------------------------- category access

    public function test_category_access_hides_other_categories_and_their_products(): void
    {
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $accessories = DB::table('categories')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Accessories', 'slug' => 'accessories', 'parent_id' => null, 'is_visible' => 1] + $stamps);
        DB::table('categories')->whereIn('id', [$this->clothes, $this->shirts])->update(['is_visible' => 1]);
        $cap = $this->product('CAP', ['price' => 5]);
        DB::table('category_product')->insert(['category_id' => $accessories, 'product_id' => $cap]);

        $this->save(['name' => 'Trade', 'categoryAccess' => ['type' => 'specific', 'categories' => [$this->clothes, $this->shirts]]]);

        $skus = fn () => collect($this->getJson('/api/web/products/products?perPage=50', self::HEADERS)->assertOk()->json('data'))->pluck('sku')->sort()->values()->all();
        $this->assertSame(['CAP', 'HAT', 'SHIRT'], $skus(), 'Guests and other groups see everything.');

        $this->signIn('Trade');
        // CAP is only in Accessories; HAT is in no category and stays visible.
        $this->assertSame(['HAT', 'SHIRT'], $skus());
        $this->getJson('/api/web/products/get-product/CAP', self::HEADERS)->assertNotFound();
        $this->getJson('/api/web/products/get-product/SHIRT', self::HEADERS)->assertOk();
        $this->postJson('/api/web/cart/add-cart', ['productId' => $cap, 'quantity' => 1], self::HEADERS)->assertNotFound();

        $tree = $this->getJson('/api/web/categories/get-categories', self::HEADERS)->assertOk()->json('data');
        $this->assertSame(['Clothes'], array_column($tree, 'name'));
        $this->assertSame(['Shirts'], array_column($tree[0]['subcategories'], 'name'));
        $this->getJson('/api/web/categories/categories/slug/accessories', self::HEADERS)->assertNotFound();

        $found = $this->getJson('/api/web/search?q=a', self::HEADERS)->assertOk()->json('data');
        $this->assertNotContains('CAP', array_column($found['products']['items'], 'sku'));
        $this->assertNotContains('Accessories', array_column($found['categories']['items'], 'name'));

        // "No categories": only products in no category.
        $this->save(['categoryAccess' => ['type' => 'none']], (int) DB::table('customer_groups')->value('id'));
        $this->assertSame(['HAT'], $skus());

        // The dashboard is never restricted.
        $list = app(\App\Http\Controllers\api\Admin\ProductController::class)->index($this->request(['perPage' => 50], 'GET'))->getData(true);
        $this->assertCount(3, $list['data'] ?? []);
    }

    // -------------------------------------------------------------- helpers

    private function save(array $data, ?int $id = null)
    {
        return app(CustomerGroupController::class)->save($this->request($data, $id ? 'PUT' : 'POST'), $id);
    }

    private function assertInvalid(array $data, string $field): void
    {
        try {
            $this->save($data);
            $this->fail("{$field} was accepted: " . json_encode($data));
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), json_encode($exception->errors()));
        }
    }

    private function priceList(string $name): int
    {
        $response = app(PriceListController::class)->save($this->request(['name' => $name, 'isActive' => true]));
        $this->assertSame(201, $response->status(), $response->getContent());

        return $response->getData(true)['data']['id'];
    }

    private function product(string $sku, array $columns): int
    {
        $id = DB::table('products')->insertGetId($columns + ['store_id' => self::STORE_ID, 'name' => ucfirst(strtolower($sku)), 'slug' => strtolower($sku), 'sku' => $sku,
            'visible_on_storefront' => 1, 'allow_purchase' => 1, 'purchasability_status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        \App\Services\ProductCache::bump(self::STORE_ID);

        return $id;
    }

    private function customer(string $email, ?string $group): int
    {
        return DB::table('customers')->insertGetId(['store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'L', 'email' => $email,
            'customer_group' => $group, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function signIn(string $group): void
    {
        $customer = $this->customer('ada@example.test', $group === '' ? null : $group);
        $user = DB::table('users')->insertGetId(['store_id' => self::STORE_ID, 'customer_id' => $customer, 'name' => 'Ada', 'email' => 'ada@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs(User::on('tenant')->findOrFail($user));
    }

    private function calculate(array $lines): array
    {
        $response = $this->postJson('/api/web/orders/order-calculate', ['isMultiAddress' => false, 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1], 'coupon' => null, 'manualDiscount' => 0,
            'products' => array_map(fn ($line) => ['product_id' => $line[0], 'quantity' => $line[1]], $lines)], self::HEADERS);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    private function request(array $data, string $method = 'POST'): Request
    {
        $request = Request::create('/api/dashboard/customer-groups', $method, $data);
        $request->headers->set('Accept', 'application/json');
        $request->attributes->set('resolved_store', $this->store);
        $request->attributes->set('tenant_store', (object) ['id' => self::STORE_ID]);
        $this->app->instance('request', $request);

        return $request;
    }
}
