<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\User;
use App\Services\DraftQuoteService;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Draft quote links written by the dashboard draft flow use the storefront
 * of the store that owns the draft (stores.legacy_store_id), on the real
 * schema. Store B's central stores.id equals store A's legacy_store_id.
 *
 * @group mysql
 */
class DraftQuoteUrlFlowTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            ['id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Smart Deals',
                'base_url' => 'smartdeals.local', 'tenant_database' => self::TENANT_DB,
                'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 4, 'store_hash' => 'store-mnopqrstuvwx', 'legacy_store_id' => 9, 'name' => 'Other store',
                'base_url' => 'https://other-store.example', 'tenant_database' => 'nts_test_other',
                'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);
    }

    public function test_dashboard_draft_save_writes_the_owning_stores_quote_url(): void
    {
        $productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('users')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$',
            'exchange_rate' => 1, 'decimal_places' => 2, 'enabled' => true, 'is_default' => true,
            'is_transactional' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $currencyId = (int) DB::table('currencies')->value('id');

        $this->actingAs(User::findOrFail($adminId), 'sanctum');
        // Dashboard "existing customer" order saved as a draft.
        $request = Request::create('/api/dashboard/orders/existing-customer', 'POST', [
            'customerId' => $customerId,
            'isDraft' => true,
            'amount' => 2500,
            'selectedCurrency' => ['id' => $currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $productId, 'quantity' => 1]],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Test Street', 'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            ],
        ]);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        $response = app(OrderController::class)->storeFromDashboard($request);

        $this->assertSame(200, $response->status(), $response->getContent());
        $draft = DB::table('orders')->where('is_draft', 1)->first();
        $this->assertNotNull($draft);
        $url = (string) $draft->isdrafturl;
        $prefix = 'smartdeals.local/cart?action=loadSavedQuote&quoteToken=';
        $this->assertStringStartsWith($prefix, $url, 'Not the store whose stores.id is 4.');

        $payload = app(DraftQuoteService::class)->decode(substr($url, strlen($prefix)));
        $this->assertSame(self::STORE_ID, $payload['store_id']);
        $this->assertSame((int) $draft->id, $payload['order_id']);
    }

    public function test_update_order_draft_save_finds_the_tenant_cart_user_and_writes_the_store_url(): void
    {
        $productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // The customer's storefront user (tenant users table, with store_id).
        $shopperId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->insert([
            'id' => 3, 'store_id' => self::STORE_ID, 'order_number' => null, 'is_draft' => true,
            'status' => 'Draft', 'customer_id' => $customerId, 'total_amount' => 25, 'shipping_cost' => 0,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'store_id' => self::STORE_ID, 'order_id' => 3, 'product_id' => $productId, 'quantity' => 1,
            'price' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // A dashboard route: User defaults to the central connection, whose
        // users table has no store_id. This request used to fail with 500.
        $request = Request::create('/api/dashboard/orders/update-order/3?isDraft=1', 'PUT', [
            'isDraft' => true,
            'comments' => 'Quote',
            'products' => [['product_id' => $productId, 'quantity' => 2]],
        ]);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        $response = app(OrderController::class)->updateFromDashboard($request, '3');

        $this->assertSame(200, $response->status(), $response->getContent());
        $url = (string) DB::table('orders')->where('id', 3)->value('isdrafturl');
        $prefix = 'smartdeals.local/cart?action=loadSavedQuote&quoteToken=';
        $this->assertStringStartsWith($prefix, $url);
        $payload = app(DraftQuoteService::class)->decode(substr($url, strlen($prefix)));
        $this->assertSame(self::STORE_ID, $payload['store_id']);
        $this->assertSame(3, $payload['order_id']);
        $this->assertSame($shopperId, $payload['user_id'], 'The tenant cart user is found.');
        // The draft cart is written for that tenant user.
        $this->assertSame(2, (int) DB::table('carts')->where('user_id', $shopperId)->where('product_id', $productId)->value('quantity'));
    }

    public function test_a_store_whose_tenant_database_is_not_connected_is_never_used(): void
    {
        $service = app(DraftQuoteService::class);

        // Store B (legacy 9) owns another tenant database, so its domain is
        // never put on a link built from this tenant's data.
        $this->assertSame('https://staging.sparemicro.com', $service->storeFrontBaseUrl(9));
        $this->assertSame('smartdeals.local', $service->storeFrontBaseUrl(self::STORE_ID));
    }
}
