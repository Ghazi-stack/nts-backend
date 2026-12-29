<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Dashboard "Add a custom product" (as in BigCommerce): a line with its own
 * name, SKU, price and quantity, not in the catalog. It is saved, priced,
 * edited, shown and placed like a catalog line, without stock.
 *
 * @group mysql
 */
class DashboardCustomProductTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;

    private int $currencyId;
    private int $productId;
    private int $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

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

        $this->currencyId = DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$', 'exchange_rate' => 1,
            'decimal_places' => 2, 'enabled' => true, 'is_default' => true, 'is_transactional' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'sku' => 'W-1', 'price' => 25, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_add_order_saves_a_custom_product_next_to_a_catalog_product(): void
    {
        $this->actingAsAdmin();
        $this->linkCustomerUser();

        $response = app(OrderController::class)->storeFromDashboard($this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->customerId,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [
                ['product_id' => $this->productId, 'quantity' => 1],
                ['custom' => true, 'name' => 'Engraving', 'sku' => 'ENG-1', 'price' => 12.5, 'quantity' => 2],
            ],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Ada Street', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
            ],
            'shippingMethod' => ['method' => 'custom', 'name' => 'Courier', 'cost' => 5],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());

        $order = Order::sole();
        // 25 + 2 x 12.50 + 5 shipping.
        $this->assertEquals(55.0, (float) $order->total_amount);

        $custom = DB::table('order_items')->where('order_id', $order->id)->where('is_custom', 1)->sole();
        $this->assertNull($custom->product_id);
        $this->assertSame('Engraving', $custom->product_name);
        $this->assertSame('ENG-1', $custom->product_sku);
        $this->assertSame(2, (int) $custom->quantity);
        $this->assertEquals(12.5, (float) $custom->price);

        // The draft's cart holds the catalog product only; stock is untouched.
        $this->assertSame([$this->productId], DB::table('carts')->where('isdraftcart', 1)->pluck('product_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(10, (int) DB::table('products')->where('id', $this->productId)->value('current_stock'));

        $products = collect((new OrderResource(Order::with('items.product')->findOrFail($order->id)))->resolve(request())['products']);
        $this->assertCount(2, $products);
        $customRow = $products->firstWhere('isCustom', true);
        $this->assertSame('Engraving', $customRow['name']);
        $this->assertSame('ENG-1', $customRow['sku']);
        $this->assertNull($customRow['id']);
    }

    public function test_a_custom_product_without_a_name_or_price_is_refused(): void
    {
        $this->actingAsAdmin();

        $response = app(OrderController::class)->storeFromDashboard($this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->customerId,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['custom' => true, 'quantity' => 1]],
        ]));

        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertSame(0, Order::count());
    }

    public function test_a_custom_product_ships_to_its_own_address(): void
    {
        $this->actingAsAdmin();
        $this->linkCustomerUser();
        $address = fn (string $firstName, string $line1) => [
            'firstName' => $firstName, 'lastName' => 'Lovelace', 'addressLine1' => $line1,
            'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
        ];

        $response = app(OrderController::class)->storeFromDashboard($this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->customerId,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'shippingDestinations' => [
                [
                    'address' => $address('Ada', '1 Ada Street'),
                    'products' => [['productId' => $this->productId, 'quantity' => 1]],
                    'shippingMethod' => ['method' => 'custom', 'name' => 'Courier', 'cost' => 5],
                ],
                [
                    'address' => $address('Byron', '2 Byron Road'),
                    'products' => [['custom' => true, 'name' => 'Gift basket', 'price' => 30, 'quantity' => 1]],
                    'shippingMethod' => ['method' => 'custom', 'name' => 'Express', 'cost' => 7],
                ],
            ],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());

        $order = Order::sole();
        $this->assertEquals(67.0, (float) $order->total_amount, '25 + 30 + 5 + 7.');
        $second = DB::table('order_consignments')->where('order_id', $order->id)->where('sequence', 2)->value('id');
        $custom = DB::table('order_items')->where('order_id', $order->id)->where('is_custom', 1)->sole();
        $this->assertSame((int) $second, (int) $custom->consignment_id);

        $consignments = OrderResource::consignmentsFor($order->fresh());
        $this->assertSame('Gift basket', $consignments[1]['items'][0]['name']);
        $this->assertTrue($consignments[1]['items'][0]['isCustom']);
    }

    public function test_edit_keeps_changes_and_removes_custom_products(): void
    {
        $this->actingAsAdmin();
        $orderId = $this->placedOrderWithCustomProduct();

        $response = $this->update([
            'products' => [
                ['productId' => $this->productId, 'quantity' => 1],
                ['custom' => true, 'name' => 'Engraving (gold)', 'price' => 15, 'quantity' => 2],
            ],
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());

        $custom = DB::table('order_items')->where('order_id', $orderId)->where('is_custom', 1)->sole();
        $this->assertSame('Engraving (gold)', $custom->product_name);
        $this->assertSame(2, (int) $custom->quantity);
        // 25 + 2 x 15 (shipping 0).
        $this->assertEquals(55.0, (float) DB::table('orders')->where('id', $orderId)->value('total_amount'));
        $this->assertSame(10, (int) DB::table('products')->where('id', $this->productId)->value('current_stock'), 'The catalog line is unchanged.');

        // Left out of the edit: removed, as BigCommerce.
        $removed = $this->update(['products' => [['productId' => $this->productId, 'quantity' => 1]]]);
        $this->assertSame(200, $removed->status(), $removed->getContent());
        $this->assertSame(0, DB::table('order_items')->where('order_id', $orderId)->where('is_custom', 1)->count());
        $this->assertEquals(25.0, (float) DB::table('orders')->where('id', $orderId)->value('total_amount'));
    }

    public function test_a_draft_with_a_custom_product_can_be_updated(): void
    {
        $this->actingAsAdmin();
        $this->linkCustomerUser();
        $created = app(OrderController::class)->storeFromDashboard($this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->customerId,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [
                ['product_id' => $this->productId, 'quantity' => 3],
                ['custom' => true, 'name' => 'Shehrose product 2', 'sku' => 'BXG696969', 'price' => 20, 'quantity' => 2],
            ],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Ada Street', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
            ],
            'shippingMethod' => ['method' => 'custom', 'name' => 'Courier', 'cost' => 5],
        ]));
        $this->assertSame(200, $created->status(), $created->getContent());
        $order = Order::sole();

        $request = $this->request('PUT', "/api/dashboard/orders/update-order/{$order->id}?isDraft=1", [
            'products' => [
                ['productId' => $this->productId, 'quantity' => 3],
                ['custom' => true, 'name' => 'Shehrose product 2', 'sku' => 'BXG696969', 'price' => 20, 'quantity' => 4],
            ],
        ]);
        $request->query->set('isDraft', '1');
        $request->setUserResolver(fn () => auth('sanctum')->user());
        $response = app(OrderController::class)->updateFromDashboard($request, (string) $order->id);
        $this->assertSame(200, $response->status(), $response->getContent());

        $custom = DB::table('order_items')->where('order_id', $order->id)->where('is_custom', 1)->sole();
        $this->assertSame(4, (int) $custom->quantity);
        // 3 x 25 + 4 x 20 + 5 shipping.
        $this->assertEquals(160.0, (float) DB::table('orders')->where('id', $order->id)->value('total_amount'));
        $this->assertSame(1, (int) DB::table('orders')->where('id', $order->id)->value('is_draft'));
    }

    public function test_invoice_and_packing_slip_name_the_custom_product(): void
    {
        $orderId = $this->placedOrderWithCustomProduct();
        $order = Order::with('items.product', 'billingInformation')->findOrFail($orderId);

        $invoice = view('pdf.invoice', ['orders' => collect([$order]), 'order' => $order, 'logoBase64' => null, 'store' => null])->render();
        $this->assertStringContainsString('Engraving', $invoice);
        $this->assertStringContainsString('ENG-1', $invoice);
        $this->assertStringContainsString('Widget', $invoice);
    }

    public function test_the_draft_link_checkout_keeps_and_charges_custom_products(): void
    {
        $orderId = $this->placedOrderWithCustomProduct();
        DB::table('orders')->where('id', $orderId)->update(['is_draft' => 1, 'order_number' => null]);
        $draft = Order::findOrFail($orderId);
        $currency = \App\Models\Currency::findOrFail($this->currencyId);
        $controller = app(OrderController::class);
        $reflection = new \ReflectionClass($controller);

        $linesMethod = $reflection->getMethod('draftCustomLines');
        $linesMethod->setAccessible(true);
        $lines = $linesMethod->invoke($controller, $draft, $currency);
        $this->assertCount(1, $lines);
        $this->assertSame('Engraving', $lines[0]['name']);
        $this->assertEquals(25.0, $lines[0]['lineTotal'], '2 x 12.50, charged with the cart.');

        // Placing the draft rebuilds its catalog items from the cart; the
        // custom product stays on the order.
        $rebuild = $reflection->getMethod('rebuildDraftItems');
        $rebuild->setAccessible(true);
        $rebuild->invoke($controller, $draft, $lines);
        $this->assertSame(0, DB::table('order_items')->where('order_id', $orderId)->where('is_custom', 0)->count());
        $this->assertSame(1, DB::table('order_items')->where('order_id', $orderId)->where('is_custom', 1)->count());
    }

    private function placedOrderWithCustomProduct(): int
    {
        $orderId = DB::table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'order_number' => 1001, 'is_draft' => 0,
            'status' => 'Awaiting Fulfillment', 'total_amount' => 50, 'shipping_cost' => 0,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'billing_address' => json_encode(['name' => 'Ada Lovelace', 'addressLine1' => '9 Billing Way', 'city' => 'Los Angeles', 'country' => 'US']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            ['store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $this->productId, 'quantity' => 1, 'price' => 25,
                'is_custom' => 0, 'product_name' => null, 'product_sku' => null, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => null, 'quantity' => 2, 'price' => 12.5,
                'is_custom' => 1, 'product_name' => 'Engraving', 'product_sku' => 'ENG-1', 'created_at' => now(), 'updated_at' => now()],
        ]);

        return $orderId;
    }

    /** The customer's storefront user, for the draft's cart rows. */
    public function test_a_guest_customer_can_be_given_an_order_but_not_a_draft(): void
    {
        // As when a storefront guest's order is cloned: the customer has no account.
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAsAdmin();
        $payload = fn (array $extra) => $this->request('POST', '/api/dashboard/orders/existing-customer', $extra + [
            'customerId' => $this->customerId,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Ada Street', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
            ],
            'saveAddressForShipping' => true,
            'shippingMethod' => ['method' => 'custom', 'name' => 'Courier', 'cost' => 5],
        ]);

        $draft = app(OrderController::class)->storeFromDashboard($payload(['isDraft' => true]));
        $this->assertSame(422, $draft->status(), $draft->getContent());
        $this->assertStringContainsString('guest', $draft->getData(true)['message']);
        $this->assertSame(0, Order::count());

        $placed = app(OrderController::class)->storeFromDashboard($payload(['isDraft' => false, 'paymentMethod' => ['method' => 'manual_payment']]));
        $this->assertSame(200, $placed->status(), $placed->getContent());
        $order = Order::sole();
        $this->assertSame('guest', $order->user_type);
        $this->assertNull($order->user_id);
        $this->assertSame($this->customerId, (int) $order->customer_id);
        $this->assertSame('Awaiting Fulfillment', $order->status);
        $this->assertEquals(30.0, (float) $order->total_amount);
    }

    private function linkCustomerUser(): void
    {
        // Customer::user(): the tenant user whose customer_id is the customer.
        DB::table('users')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function update(array $payload)
    {
        $request = $this->request('PUT', '/api/dashboard/orders/update-order/1001', $payload);
        if ($user = auth('sanctum')->user()) {
            $request->setUserResolver(fn () => $user);
        }

        return app(OrderController::class)->updateFromDashboard($request, '1001');
    }

    private function actingAsAdmin(): void
    {
        $adminId = DB::connection('central')->table('users')->insertGetId([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => bcrypt('secret123'), 'userRole' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::on('central')->findOrFail($adminId), 'sanctum');
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
