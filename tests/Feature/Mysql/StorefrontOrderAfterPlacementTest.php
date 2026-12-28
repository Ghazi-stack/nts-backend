<?php

namespace Tests\Feature\Mysql;

use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * What a shopper reads after an order is placed (storefront):
 *  - ownership of order-detail / track-order: a registered customer's order
 *    needs the owner's token, a billing email opens only genuine guest
 *    orders, guest credentials work with or without a token, and a token of
 *    another store's user is no identity;
 *  - storefront order responses carry no merchant-only fields;
 *  - placed orders are addressed by order number (order-details,
 *    order-items), status codes (404/422) and trackingCarrier.
 *
 * @group mysql
 */
class StorefrontOrderAfterPlacementTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const OTHER_STORE_ID = 5;
    private const STORE_HASH = 'store-abcdefghijkl';
    private const SESSION = 'guest-session-after-placement';

    private int $productId;
    private User $ada;
    private User $grace;
    private User $foreigner;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        DB::table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$', 'decimal_places' => 2,
            'exchange_rate' => 1, 'is_default' => true, 'is_transactional' => true, 'enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Lamp', 'price' => 20, 'cost_price' => 7.5,
            'tax_class' => 'internal-tax-class', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->ada = $this->user('ada@example.test');
        $this->grace = $this->user('grace@example.test');
        $this->foreigner = $this->user('ada@example.test', self::OTHER_STORE_ID);
    }

    // ------------------------------------------------------------ #3 ownership: order-detail

    public function test_registered_customers_order_is_not_readable_by_billing_email(): void
    {
        $this->order('1001', userId: $this->ada->id, email: 'ada@example.test');

        // Guest with the owner's email: refused.
        $this->detail('1001', email: 'ada@example.test')->assertNotFound()->assertJsonPath('message', 'Order not found.');
        // Another signed-in shopper with the email: refused.
        Sanctum::actingAs($this->grace);
        $this->detail('1001', email: 'ada@example.test')->assertNotFound();
        // The owner's token: allowed.
        Sanctum::actingAs($this->ada);
        $this->detail('1001')->assertOk()->assertJsonPath('data.orderNumber', '1001');
    }

    public function test_guest_order_linked_to_a_registered_account_needs_the_session_not_the_email(): void
    {
        $customerId = $this->customer('ada@example.test');
        DB::table('users')->where('id', $this->ada->id)->update(['customer_id' => $customerId]);
        $this->order('1001', sessionId: self::SESSION, email: 'ada@example.test', customerId: $customerId);

        $this->detail('1001', email: 'ada@example.test')->assertNotFound();
        $this->detail('1001', session: self::SESSION)->assertOk();
    }

    public function test_genuine_guest_order_is_readable_by_email_or_session(): void
    {
        $customerId = $this->customer('walk-in@example.test');
        $this->order('1001', sessionId: self::SESSION, email: ' Walk-In@Example.test ', customerId: $customerId);

        $this->detail('1001', email: 'walk-in@example.test')->assertOk();
        $this->detail('1001', session: '"' . self::SESSION . '"')->assertOk();
        $this->detail('1001', email: 'someone@example.test')->assertNotFound();
    }

    public function test_signed_in_shopper_can_use_guest_credentials_for_a_guest_order(): void
    {
        // #37: a valid token no longer switches the guest credentials off.
        $this->order('1001', sessionId: self::SESSION, email: 'walk-in@example.test');
        Sanctum::actingAs($this->grace);

        $this->detail('1001', session: self::SESSION)->assertOk();
        $this->detail('1001', email: 'walk-in@example.test')->assertOk();
        $this->detail('1001')->assertNotFound();
    }

    public function test_token_of_another_stores_user_is_no_identity(): void
    {
        // Same user id space in one tenant database: the user of store 5 must
        // not read store 4's orders even if user_id happens to match.
        $this->order('1001', userId: $this->foreigner->id);
        Sanctum::actingAs($this->foreigner);

        $this->detail('1001')->assertNotFound();
        $this->getJson('/api/web/orders/my-orders', $this->headers())->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/web/orders/my-orders-list', $this->headers())->assertStatus(401);
    }

    // ------------------------------------------------------------ #3 track-order, #11

    public function test_track_order_validation_errors_are_422(): void
    {
        $this->postJson('/api/web/orders/track-order', ['email' => 'not-an-email'], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonValidationErrors(['orderNumber', 'email']);
    }

    public function test_track_order_opens_guest_orders_by_email_but_not_registered_ones(): void
    {
        $this->order('1001', email: 'walk-in@example.test');
        $this->order('1002', userId: $this->ada->id, email: 'ada@example.test');

        $this->postJson('/api/web/orders/track-order', ['orderNumber' => '1001', 'email' => ' WALK-IN@example.test '], $this->headers())
            ->assertOk()->assertJsonPath('data.products.0', 'Lamp');
        $this->postJson('/api/web/orders/track-order', ['orderNumber' => '1002', 'email' => 'ada@example.test'], $this->headers())
            ->assertNotFound();

        Sanctum::actingAs($this->ada);
        $this->postJson('/api/web/orders/track-order', ['orderNumber' => '1002', 'email' => 'ada@example.test'], $this->headers())
            ->assertOk();
    }

    // ------------------------------------------------------------ #2 field exposure

    public function test_storefront_order_resources_hide_merchant_only_fields(): void
    {
        $id = $this->order('1001', userId: $this->ada->id, attributes: [
            'staff_notes' => 'VIP, check fraud', 'ip_address' => '203.0.113.5',
        ]);
        DB::table('payments')->insert([
            'order_id' => $id, 'stripe_session_id' => 'pi_secret_123', 'amount' => 20, 'payment_status' => 'succeeded',
            'risk_score' => 80, 'risk_level' => 'elevated', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs($this->ada);

        foreach ([
            $this->getJson('/api/web/orders/show/1001?isDraft=0', $this->headers())->assertOk()->json('data'),
            $this->getJson('/api/web/orders/my-orders', $this->headers())->assertOk()->json('data.0'),
        ] as $order) {
            $this->assertSame('1001', $order['orderNumber']);
            $this->assertNull($order['staffNotes']);
            $this->assertArrayNotHasKey('ipAddress', $order);
            $this->assertArrayNotHasKey('fraudStatus', $order);
            $this->assertSame(['paymentStatusLabel', 'amount', 'discountAmount', 'paymentStatus'], array_keys($order['payment']));
            $this->assertArrayNotHasKey('id', $order['billingInformation']);
            $this->assertArrayNotHasKey('userId', $order['billingInformation']);
            $this->assertArrayNotHasKey('costPrice', $order['products'][0]);
            $this->assertArrayNotHasKey('taxClass', $order['products'][0]);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $order['createdAtIso']);
            $this->assertStringNotContainsString('pi_secret_123', json_encode($order));
            $this->assertStringNotContainsString('VIP', json_encode($order));
        }

        $detail = $this->detail('1001')->assertOk()->json('data');
        $this->assertArrayNotHasKey('costPrice', $detail['products'][0]);
        $this->assertNotNull($detail['createdAtIso']);
    }

    public function test_dashboard_order_resource_is_unchanged(): void
    {
        $id = $this->order('1001', attributes: ['staff_notes' => 'VIP', 'ip_address' => '203.0.113.5']);
        $order = \App\Models\Order::with('items.product', 'payment', 'billingInformation')->findOrFail($id);

        $data = (new \App\Http\Resources\OrderResource($order))->resolve(request());
        $this->assertSame('VIP', $data['staffNotes']);
        $this->assertSame('203.0.113.5', $data['ipAddress']);
        $this->assertArrayHasKey('costPrice', $data['products'][0]);
        $this->assertArrayHasKey('createdAtIso', $data);
    }

    // ------------------------------------------------------------ #2 / #14 order-details

    public function test_order_details_uses_the_order_number_and_404_when_not_found(): void
    {
        $id = $this->order('1001', userId: $this->ada->id, attributes: ['staff_notes' => 'VIP']);
        $this->order('1002', userId: $this->grace->id);
        Sanctum::actingAs($this->ada);

        $order = $this->postJson('/api/web/orders/order-details', ['orderId' => '1001'], $this->headers())
            ->assertOk()->json('order.0');
        $this->assertSame('1001', $order['id']);
        $this->assertNotSame((string) $id, (string) $order['id']);
        $this->assertNull($order['staffNotes']);
        $this->assertArrayNotHasKey('costPrice', $order['products'][0]);
        $this->assertArrayNotHasKey('notes', $order['customer'] ?? []);

        foreach (['1002', (string) $id, 'nope'] as $identifier) {
            $this->postJson('/api/web/orders/order-details', ['orderId' => $identifier], $this->headers())
                ->assertNotFound()
                ->assertExactJson(['status' => false, 'message' => 'Order not found or access denied']);
        }
    }

    // ------------------------------------------------------------ #2 order-items

    public function test_order_items_accept_the_order_number_and_the_owned_legacy_id_only(): void
    {
        $id = $this->order('1001', userId: $this->ada->id);
        $graceId = $this->order('1002', userId: $this->grace->id);
        Sanctum::actingAs($this->ada);

        $response = $this->getJson('/api/web/order-items/order-items/1001', $this->headers())->assertOk()
            ->assertJsonPath('orderNumber', '1001')
            ->assertJsonPath('data.0.productId', $this->productId);
        $this->assertArrayNotHasKey('costPrice', $response->json('data.0.product'));

        // Legacy internal id: only the caller's own order.
        $this->getJson('/api/web/order-items/order-items/' . $id, $this->headers())->assertOk()->assertJsonPath('orderNumber', '1001');
        $this->getJson('/api/web/order-items/order-items/' . $graceId, $this->headers())->assertNotFound();
        $this->getJson('/api/web/order-items/order-items/1002', $this->headers())->assertNotFound();
    }

    // ------------------------------------------------------------ #24 shipments

    public function test_shipments_return_the_tracking_carrier_and_a_storefront_order(): void
    {
        $id = $this->order('1001', userId: $this->ada->id, attributes: ['ip_address' => '203.0.113.5']);
        DB::table('shipments')->insert([
            'store_id' => self::STORE_ID, 'order_id' => $id, 'shipped_to' => 'Ada', 'date_shipped' => '2026-12-06',
            'tracking_carrie' => 'UPS', 'tracking_number' => '1Z999', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs($this->ada);

        $shipment = $this->getJson('/api/web/shipments', $this->headers())->assertOk()->json('data.0');
        $this->assertSame('UPS', $shipment['trackingCarrier']);
        $this->assertSame('2026-12-06', $shipment['dateShippedIso']);
        $this->assertSame('UPS', $shipment['order']['carrierCode']);
        $this->assertArrayNotHasKey('ipAddress', $shipment['order']);

        Sanctum::actingAs($this->grace);
        $this->getJson('/api/web/shipments', $this->headers())->assertOk()->assertJsonCount(0, 'data');
    }

    // ------------------------------------------------------------ returns

    public function test_return_requests_hide_product_cost(): void
    {
        $this->order('1001', userId: $this->ada->id);
        Sanctum::actingAs($this->ada);

        $created = $this->postJson('/api/web/orders/return-order', ['orderId' => '1001', 'reason' => 'Broken'], $this->headers())
            ->assertOk()->json('data');
        $this->assertSame('1001', $created['orderId']);
        $this->assertArrayNotHasKey('costPrice', $created['product'][0]);
        $this->assertFalse($created['isSubmit']);

        $listed = $this->getJson('/api/web/orders/customer-return-requests', $this->headers())->assertOk()->json('data');
        $this->assertCount(1, $listed);
        $this->assertArrayNotHasKey('costPrice', $listed[0]['product'][0]);

        Sanctum::actingAs($this->grace);
        $this->getJson('/api/web/orders/customer-return-requests', $this->headers())->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/web/orders/return-order', ['orderId' => '1001'], $this->headers())->assertNotFound();
    }

    // ------------------------------------------------------------ helpers

    private function headers(array $extra = []): array
    {
        return ['X-Store-Hash' => self::STORE_HASH] + $extra;
    }

    private function detail(string $orderId, ?string $session = null, ?string $email = null)
    {
        $query = http_build_query(array_filter(['orderId' => $orderId, 'email' => $email], fn ($v) => $v !== null));
        $headers = $this->headers();
        if ($session !== null) {
            $headers['X-Session-ID'] = $session;
        }

        return $this->getJson('/api/web/orders/order-detail?' . $query, $headers);
    }

    /** @return int internal orders.id */
    private function order(
        string $orderNumber,
        ?int $userId = null,
        ?string $sessionId = null,
        string $email = 'ada@example.test',
        ?int $customerId = null,
        array $attributes = []
    ): int {
        $billingId = DB::table('billing_information')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => $email,
            'address_line_1' => '1 Main Street', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Keep internal ids well away from the order numbers.
        $id = 900 + DB::table('orders')->count() + 1;
        DB::table('orders')->insert($attributes + [
            'id' => $id, 'store_id' => self::STORE_ID, 'order_number' => $orderNumber, 'is_draft' => 0,
            'user_id' => $userId, 'session_id' => $sessionId, 'customer_id' => $customerId,
            'billing_information_id' => $billingId,
            'status' => 'Awaiting Fulfillment', 'total_amount' => 20, 'shipping_cost' => 0,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'order_id' => $id, 'product_id' => $this->productId, 'quantity' => 1, 'price' => 20,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function customer(string $email): int
    {
        return DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => $email,
            'notes' => 'Merchant note', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $email, int $storeId = self::STORE_ID): User
    {
        $id = DB::table('users')->insertGetId([
            'store_id' => $storeId, 'name' => $email, 'email' => $email, 'password' => bcrypt('secret123'),
            'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::on('tenant')->findOrFail($id);
    }
}
