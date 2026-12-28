<?php

namespace Tests\Feature\Mysql;

use App\Events\ShipmentCreated;
use App\Http\Controllers\api\Web\OrderController;
use App\Http\Controllers\api\Web\ShipmentController;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * ISSUE-000209/210: a multi-address order is ONE order with a consignment per
 * shipping address (as BigCommerce). Each consignment has its own address,
 * shipping and items, and is shipped on its own. Single-address orders keep
 * their existing behaviour.
 *
 * @group mysql
 */
class MultiAddressConsignmentTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;

    private int $currencyId;
    private int $productId;
    private int $otherProductId;
    private int $customerId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Event::fake([ShipmentCreated::class]);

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
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->otherProductId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Gadget', 'price' => 40, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_dashboard_order_with_two_addresses_is_one_order_with_two_consignments(): void
    {
        $this->actingAsAdmin();
        // A dashboard order needs a customer with a storefront account.
        DB::table('users')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $address = fn (string $firstName, string $line1) => [
            'firstName' => $firstName, 'lastName' => 'Lovelace', 'addressLine1' => $line1,
            'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
        ];

        $response = app(OrderController::class)->storeFromDashboard($this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->customerId,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '9 Billing Way', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
            ],
            'shippingDestinations' => [
                [
                    'address' => $address('Ada', '1 Ada Street'),
                    'products' => [['productId' => $this->productId, 'quantity' => 2]],
                    'shippingMethod' => ['method' => 'custom', 'name' => 'Courier', 'cost' => 5],
                ],
                [
                    'address' => $address('Byron', '2 Byron Road'),
                    'products' => [['productId' => $this->otherProductId, 'quantity' => 1]],
                    'shippingMethod' => ['method' => 'custom', 'name' => 'Express', 'cost' => 7.5],
                ],
            ],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());

        $order = Order::sole();
        $this->assertTrue((bool) $order->is_multi_address);
        $this->assertEquals(12.5, (float) $order->shipping_cost, 'Every consignment\'s shipping, once.');

        $consignments = DB::table('order_consignments')->where('order_id', $order->id)->orderBy('sequence')->get();
        $this->assertSame(['1 Ada Street', '2 Byron Road'], $consignments->pluck('address_line_1')->all());
        $this->assertSame(['Courier', 'Express'], $consignments->pluck('shipping_method')->all());
        $this->assertSame([5.0, 7.5], $consignments->pluck('shipping_cost')->map(fn ($v) => (float) $v)->all());

        // The destinations' products are the order's, each in its consignment.
        $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get();
        $this->assertSame([$this->productId, $this->otherProductId], $items->pluck('product_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($consignments->pluck('id')->all(), $items->pluck('consignment_id')->all());

        $resource = OrderResource::consignmentsFor($order->fresh());
        $this->assertCount(2, $resource);
        $this->assertSame('Ada', $resource[0]['shippingAddress']['firstName']);
        $this->assertSame(2, $resource[0]['itemCount']);
        $this->assertFalse($resource[0]['isShipped']);
    }

    public function test_each_consignment_is_shipped_on_its_own(): void
    {
        $this->actingAsAdmin();
        [$order, $first, $second] = $this->multiAddressOrder();
        $controller = app(ShipmentController::class);

        // Which address is shipped must be named.
        $missing = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18']));
        $this->assertSame(422, $missing->status());

        $foreign = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => 999]));
        $this->assertSame(422, $foreign->status());

        $shipped = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', [
            'orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => $first, 'trackingId' => 'TRACK-1',
        ]));
        $this->assertSame(201, $shipped->status(), $shipped->getContent());
        $data = $shipped->getData(true)['data'];
        $this->assertSame($first, $data['consignmentId']);
        $this->assertSame('Ada Lovelace', $data['shippedTo'], 'Defaults to the consignment\'s name.');
        $this->assertSame(['Widget'], array_column($data['orderProducts'], 'productName'));

        // The same address cannot be shipped twice; the other one can.
        $again = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => $first]));
        $this->assertSame(409, $again->status());
        $other = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => $second]));
        $this->assertSame(201, $other->status(), $other->getContent());
        $this->assertSame(['Gadget'], array_column($other->getData(true)['data']['orderProducts'], 'productName'));

        $consignments = OrderResource::consignmentsFor($order->fresh());
        $this->assertSame([true, true], array_column($consignments, 'isShipped'));
        $this->assertSame('TRACK-1', $consignments[0]['shipments'][0]['trackingNumber']);
    }

    public function test_an_address_can_ship_in_parts(): void
    {
        $this->actingAsAdmin();
        [$order, $first, $second] = $this->multiAddressOrder();
        // The same product at both addresses, and a custom product at the first.
        DB::table('order_items')->where('consignment_id', $first)->update(['quantity' => 3]);
        DB::table('order_items')->insert([
            ['store_id' => self::STORE_ID, 'order_id' => $order->id, 'product_id' => $this->productId, 'quantity' => 2, 'price' => 25,
                'consignment_id' => $second, 'product_name' => null, 'is_custom' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => self::STORE_ID, 'order_id' => $order->id, 'product_id' => null, 'quantity' => 1, 'price' => 10,
                'consignment_id' => $first, 'product_name' => 'Engraving', 'is_custom' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $controller = app(ShipmentController::class);
        $ship = fn (array $payload) => $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18'] + $payload));

        $part = $ship(['consignmentId' => $first, 'products' => [['productId' => $this->productId, 'quantity' => 1]]]);
        $this->assertSame(201, $part->status(), $part->getContent());
        $this->assertSame([['Widget', 1]], array_map(fn ($row) => [$row['productName'], $row['quantity']], $part->getData(true)['data']['orderProducts']));
        $this->assertSame('Partially Shipped', $part->getData(true)['orderStatus']);

        // Only the first address moved, and it is not finished.
        [$one, $two] = OrderResource::consignmentsFor($order->fresh());
        $this->assertSame([false, 1, 3], [$one['isShipped'], $one['quantityShipped'], $one['quantityRemaining']]);
        $this->assertSame([false, 0, 3], [$two['isShipped'], $two['quantityShipped'], $two['quantityRemaining']]);

        // A product of the other address, or more than this address has left.
        foreach ([[$this->otherProductId, 1], [$this->productId, 3]] as [$productId, $quantity]) {
            try {
                $ship(['consignmentId' => $first, 'products' => [['productId' => $productId, 'quantity' => $quantity]]]);
                $this->fail('Expected a validation error.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }

        // No products: the rest of the address, custom product included.
        $rest = $ship(['consignmentId' => $first]);
        $this->assertSame([['Widget', 2], ['Engraving', 1]], array_map(fn ($row) => [$row['productName'], $row['quantity']], $rest->getData(true)['data']['orderProducts']));
        $this->assertSame('Partially Shipped', $rest->getData(true)['orderStatus']);
        $this->assertFalse($rest->getData(true)['isFullyShipped']);
        $this->assertSame(409, $ship(['consignmentId' => $first])->status());

        $last = $ship(['consignmentId' => $second]);
        $this->assertSame('Shipped', $last->getData(true)['orderStatus']);
        $this->assertTrue($last->getData(true)['isFullyShipped']);
        $this->assertSame([true, true], array_column(OrderResource::consignmentsFor($order->fresh()), 'isShipped'));
    }

    public function test_single_address_order_keeps_one_shipment(): void
    {
        $this->actingAsAdmin();
        DB::table('orders')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'order_number' => 1001, 'is_draft' => 0,
            'status' => 'Pending', 'total_amount' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $controller = app(ShipmentController::class);

        $created = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18']));
        $this->assertSame(201, $created->status(), $created->getContent());
        $this->assertNull($created->getData(true)['data']['consignmentId']);

        $again = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18']));
        $this->assertSame(409, $again->status());
        $this->assertSame([], OrderResource::consignmentsFor(Order::sole()));
    }

    public function test_order_status_follows_the_consignment_shipments(): void
    {
        $this->actingAsAdmin();
        [$order, $first, $second] = $this->multiAddressOrder();
        $controller = app(ShipmentController::class);

        $shipped = $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => $first]));
        $this->assertSame('Partially Shipped', $shipped->getData(true)['orderStatus']);
        $this->assertSame('Partially Shipped', DB::table('orders')->where('id', $order->id)->value('status'));

        $controller->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => $second]));
        $this->assertSame('Shipped', DB::table('orders')->where('id', $order->id)->value('status'));

        // Deleting a shipment: back to Partially Shipped, then Awaiting Shipment.
        $firstShipmentId = (int) DB::table('shipments')->where('consignment_id', $first)->value('id');
        $controller->destroy($this->request('DELETE', '/api/dashboard/shipments/destroy-shipment', ['ids' => [$firstShipmentId]]));
        $this->assertSame('Partially Shipped', DB::table('orders')->where('id', $order->id)->value('status'));

        $secondShipmentId = (int) DB::table('shipments')->where('consignment_id', $second)->value('id');
        $controller->destroy($this->request('DELETE', '/api/dashboard/shipments/destroy-shipment', ['ids' => [$secondShipmentId]]));
        $this->assertSame('Awaiting Shipment', DB::table('orders')->where('id', $order->id)->value('status'));
    }

    public function test_a_cancelled_multi_address_order_keeps_its_status_when_shipped(): void
    {
        $this->actingAsAdmin();
        [$order, $first] = $this->multiAddressOrder();
        DB::table('orders')->where('id', $order->id)->update(['status' => 'Cancelled']);

        app(ShipmentController::class)->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => $first]));
        $this->assertSame('Cancelled', DB::table('orders')->where('id', $order->id)->value('status'));
    }

    public function test_edit_changes_keeps_adds_and_removes_shipping_addresses(): void
    {
        $this->actingAsAdmin();
        [$order, $first, $second] = $this->multiAddressOrder();

        $response = $this->update([
            'shippingDestinations' => [
                [
                    // Address changed, shipping kept (Courier, 5).
                    'consignmentId' => $first,
                    'address' => ['firstName' => 'Ada', 'lastName' => 'Lovelace', 'addressLine1' => '10 New Street',
                        'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US'],
                    'products' => [['productId' => $this->productId, 'quantity' => 2]],
                ],
                [
                    // A new address with its own shipping; consignment 2 is removed.
                    'address' => ['firstName' => 'Mary', 'lastName' => 'Shelley', 'addressLine1' => '3 Mary Lane',
                        'city' => 'Austin', 'state' => 'TX', 'zip' => '73301', 'country' => 'US'],
                    'products' => [['productId' => $this->otherProductId, 'quantity' => 1]],
                    'shippingMethod' => ['method' => 'custom', 'name' => 'Express', 'cost' => 9],
                ],
            ],
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());

        $consignments = DB::table('order_consignments')->where('order_id', $order->id)->orderBy('sequence')->get();
        $this->assertCount(2, $consignments);
        $this->assertSame($first, (int) $consignments[0]->id);
        $this->assertSame('10 New Street', $consignments[0]->address_line_1);
        $this->assertSame('Courier', $consignments[0]->shipping_method);
        $this->assertEquals(5.0, (float) $consignments[0]->shipping_cost);
        $this->assertSame('Mary', $consignments[1]->first_name);
        $this->assertEquals(9.0, (float) $consignments[1]->shipping_cost);
        $this->assertNull(DB::table('order_consignments')->where('id', $second)->first(), 'Removed address is deleted.');

        $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get();
        $this->assertSame([2, 1], $items->pluck('quantity')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($consignments->pluck('id')->all(), $items->pluck('consignment_id')->all());

        $saved = DB::table('orders')->where('id', $order->id)->first();
        $this->assertEquals(14.0, (float) $saved->shipping_cost);
        // 2 x 25 + 1 x 40 + 14 shipping.
        $this->assertEquals(104.0, (float) $saved->total_amount);
    }

    public function test_edit_cannot_remove_a_shipped_address_or_edit_items_without_addresses(): void
    {
        $this->actingAsAdmin();
        [$order, $first, $second] = $this->multiAddressOrder();
        app(ShipmentController::class)->store($this->request('POST', '/api/dashboard/shipments/add-shipment', ['orderId' => '1001', 'dateShipped' => '2026-12-18', 'consignmentId' => $second]));

        $removed = $this->update([
            'shippingDestinations' => [[
                'consignmentId' => $first,
                'address' => ['firstName' => 'Ada', 'lastName' => 'Lovelace', 'addressLine1' => '1 Test Street',
                    'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US'],
                'products' => [['productId' => $this->productId, 'quantity' => 1]],
            ]],
        ]);
        $this->assertSame(422, $removed->status(), $removed->getContent());
        $this->assertSame(2, DB::table('order_consignments')->where('order_id', $order->id)->count());

        // Items of a multi-address order are edited per address.
        $flat = $this->update(['products' => [['productId' => $this->productId, 'quantity' => 3]]]);
        $this->assertSame(422, $flat->status(), $flat->getContent());
        $this->assertSame(2, DB::table('order_items')->where('order_id', $order->id)->count());
    }

    public function test_invoice_lists_every_shipping_address(): void
    {
        [$order] = $this->multiAddressOrder();
        $html = view('pdf.invoice', [
            'orders' => collect([Order::with('items.product', 'billingInformation')->findOrFail($order->id)]),
            'order' => $order,
            'logoBase64' => null,
            'store' => null,
        ])->render();

        $this->assertStringContainsString('Shipping address 1 of 2', $html);
        $this->assertStringContainsString('Shipping address 2 of 2', $html);
        $this->assertStringContainsString('Byron Lovelace', $html);
    }

    public function test_a_multi_address_draft_placed_at_checkout_drops_its_old_consignments(): void
    {
        [$order] = $this->multiAddressOrder();
        DB::table('orders')->where('id', $order->id)->update(['is_draft' => 1, 'order_number' => null]);

        $controller = app(OrderController::class);
        $clear = (new \ReflectionClass($controller))->getMethod('clearDraftConsignments');
        $clear->setAccessible(true);
        $clear->invoke($controller, Order::findOrFail($order->id));

        $this->assertSame(0, DB::table('order_consignments')->where('order_id', $order->id)->count());
        $this->assertSame(0, (int) DB::table('orders')->where('id', $order->id)->value('is_multi_address'));
    }

    /** @return array{0: Order, 1: int, 2: int} */
    private function multiAddressOrder(): array
    {
        $orderId = DB::table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'order_number' => 1001, 'is_draft' => 0,
            'status' => 'Awaiting Fulfillment', 'total_amount' => 77.5, 'shipping_cost' => 12.5, 'is_multi_address' => 1,
            'billing_address' => json_encode(['name' => 'Ada Lovelace', 'addressLine1' => '9 Billing Way', 'city' => 'Los Angeles', 'country' => 'US']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $consignment = fn (int $sequence, string $firstName, float $cost) => DB::table('order_consignments')->insertGetId([
            'store_id' => self::STORE_ID, 'order_id' => $orderId, 'sequence' => $sequence,
            'first_name' => $firstName, 'last_name' => 'Lovelace', 'address_line_1' => $sequence . ' Test Street',
            'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
            'shipping_method' => 'Courier', 'shipping_cost' => $cost, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $first = $consignment(1, 'Ada', 5);
        $second = $consignment(2, 'Byron', 7.5);
        DB::table('order_items')->insert([
            ['store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $this->productId, 'quantity' => 1, 'price' => 25,
                'consignment_id' => $first, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $this->otherProductId, 'quantity' => 1, 'price' => 40,
                'consignment_id' => $second, 'created_at' => now(), 'updated_at' => now()],
        ]);

        return [Order::findOrFail($orderId), $first, $second];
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
