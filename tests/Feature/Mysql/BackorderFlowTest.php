<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\InventoryItemController;
use App\Http\Controllers\api\Admin\ProductController;
use App\Http\Controllers\api\Web\CartController;
use App\Http\Controllers\api\Web\OrderController;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryStock;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Backorders from the product to the order, on the real tenant schema:
 * on hand 5, safety stock 1, backorder limit 10 (checked on BigCommerce).
 *
 * @group mysql
 */
class BackorderFlowTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.admin_notification_address' => null]);
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Store A',
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'sku' => 'W-1', 'price' => 10, 'track_inventory' => 1, 'current_stock' => 5,
            'safety_stock' => 1, 'backorder_limit' => 10, 'visible_on_storefront' => 1, 'allow_purchase' => 1,
            'purchasability_status' => 'available', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inventory_settings')->insert([
            'store_id' => self::STORE_ID, 'show_shipping_expectation' => 1, 'shipping_expectation_message' => 'Two parcels',
            'backorder_messages' => json_encode([['id' => 1, 'name' => 'Default', 'message' => 'Ships in 2 weeks', 'isDefault' => true]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_cart_shows_and_limits_the_units_on_backorder(): void
    {
        $guest = ['X-Session-ID' => 'guest-a'];
        $carts = app(CartController::class);
        $added = $carts->storeCart($this->request('POST', ['productId' => $this->productId, 'quantity' => 6], $guest));
        $this->assertSame(201, $added->status(), $added->getContent());

        $cart = $carts->index($this->request('GET', [], $guest))->getData(true);
        $this->assertSame(
            ['quantityOnHand' => 4, 'quantityBackordered' => 2, 'quantityOutOfStock' => 0, 'backorderMessage' => 'Ships in 2 weeks'],
            $cart['data'][0]['stockPosition']
        );
        $this->assertStringContainsString('Two parcels', json_encode($cart));

        $tooMany = $carts->storeCart($this->request('POST', ['productId' => $this->productId, 'quantity' => 9], $guest));
        $this->assertSame(422, $tooMany->status(), $tooMany->getContent());
        $this->assertSame([4, 10], [$tooMany->getData(true)['availableQuantity'], $tooMany->getData(true)['availableQuantityForBackorder']]);
        $this->assertStock(5, 0);
    }

    public function test_an_order_is_edited_listed_and_completed(): void
    {
        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::findOrFail($adminId), 'sanctum');
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'order_number' => '1001', 'is_draft' => 0, 'status' => 'Awaiting Fulfillment', 'total_amount' => 60,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->request('POST', []);
        $order = Order::findOrFail($orderId);
        $item = $order->items()->create(['store_id' => self::STORE_ID, 'product_id' => $this->productId, 'quantity' => 6, 'price' => 10]);
        $this->assertTrue(app(InventoryStock::class)->reserveLine($order, $item, Product::findOrFail($this->productId)));
        $this->assertStock(1, 2);

        $edit = fn (int $quantity) => app(OrderController::class)->updateFromDashboard(
            $this->request('PUT', ['products' => [['productId' => $this->productId, 'quantity' => $quantity]]]),
            '1001'
        );
        $response = $edit(8);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertStock(1, 4);
        $this->assertSame(422, $edit(15)->status());
        $this->assertStock(1, 4);

        $list = fn () => app(OrderController::class)->index($this->request('GET', ['status' => 'On Backorder']))->getData(true);
        $row = $list()['data'][0];
        $this->assertSame([4, 4], [$row['products'][0]['quantityReadyToShip'], $row['products'][0]['quantityBackordered']]);
        $this->assertSame('Two parcels', $row['backorderShippingExpectationMessage']);

        $this->assertSame(200, $edit(4)->status());
        $this->assertStock(1, 0);
        $this->assertSame([], $list()['data']);

        $this->assertSame(200, $edit(7)->status());
        $this->assertCount(1, $list()['data']);
        Order::findOrFail($orderId)->update(['status' => 'Completed']);
        $this->assertSame([], $list()['data']);
    }

    public function test_dashboard_lists_filter_and_save_backorder_fields(): void
    {
        // Safety stock above on hand: the subtraction goes below zero.
        DB::table('products')->insert(['store_id' => self::STORE_ID, 'name' => 'Short', 'sku' => 'S-1', 'price' => 10, 'track_inventory' => 1,
            'current_stock' => 0, 'safety_stock' => 9, 'backorder_limit' => 2, 'created_at' => now(), 'updated_at' => now()]);

        $response = app(ProductController::class)->index($this->request('GET', ['availableToSellMin' => 1, 'sortBy' => 'availableToSell', 'sortOrder' => 'desc']));
        $this->assertSame(200, $response->status(), substr($response->getContent(), 0, 500));
        $this->assertStringContainsString('W-1', $response->getContent());
        $this->assertStringNotContainsString('S-1', $response->getContent());

        $inventory = app(InventoryItemController::class);
        $this->assertSame(14, $inventory->index($this->request('GET', ['productIds' => (string) $this->productId]))->getData(true)['data'][0]['availableToSell']);
        $saved = $inventory->update($this->request('PUT', ['items' => [['productId' => $this->productId, 'adjustBy' => 2, 'backorderLimit' => null, 'bpn' => 'BIN']]]));
        $this->assertSame(200, $saved->status(), $saved->getContent());
        $this->assertTrue($saved->getData(true)['data'][0]['unlimitedBackorder']);
        $this->assertStock(7, 0);
        $this->assertNull(DB::table('products')->where('id', $this->productId)->value('backorder_limit'));
    }

    private function assertStock(int $onHand, int $backordered): void
    {
        $row = DB::table('products')->where('id', $this->productId)->first();
        $this->assertSame([$onHand, $backordered], [(int) $row->current_stock, (int) $row->qty_backordered]);
    }

    private function request(string $method, array $parameters, array $headers = []): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create('/api/dashboard/x', $method, $parameters, [], [], $server);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        if ($user = auth('sanctum')->user()) {
            $request->setUserResolver(fn () => $user);
        }
        $this->app->instance('request', $request);

        return $request;
    }
}
