<?php

namespace Tests\Feature\Mysql;

use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * GET /api/web/orders/order-detail?orderId=<order number>: who may read a
 * placed order, and that the response (currency, display currency, product
 * overrides, calculation) is unchanged.
 *
 * Rules: store (legacy_store_id) + not draft + public order number, then
 *  - signed-in shopper: own orders (user_id) only;
 *  - guest: matching X-Session-ID OR matching billing email (either one).
 */
class OrderDetailAccessTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;          // stores.legacy_store_id
    private const REGISTRY_ID = 1;       // stores.id (never used for tenant rows)
    private const OTHER_STORE_ID = 5;
    private const STORE_HASH = 'store-abcdefghijkl';
    private const SESSION = '94c361eec79f63de155eac009946ae59';

    private int $productId;
    private User $shopper;
    private User $otherShopper;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('central')->table('stores')->insert([
            'id' => self::REGISTRY_ID, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', self::REGISTRY_ID)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        DB::table('currencies')->insert([
            $this->currency('USD', '$', 1, 2, default: true),
            $this->currency('GBP', '£', 0.8, 2, default: false),
        ]);
        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Lamp', 'price' => 20, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->shopper = $this->user('ada@example.test');
        $this->otherShopper = $this->user('grace@example.test');
    }

    // ------------------------------------------------------------ signed-in shoppers

    public function test_signed_in_shopper_reads_their_own_order(): void
    {
        $this->order('600078', userId: $this->shopper->id);
        Sanctum::actingAs($this->shopper);

        $this->detail('600078')->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.orderNumber', '600078');
    }

    public function test_signed_in_shopper_cannot_read_another_shoppers_order(): void
    {
        $this->order('600078', userId: $this->otherShopper->id, sessionId: self::SESSION, email: 'ada@example.test');
        Sanctum::actingAs($this->shopper);

        // Neither a matching session nor a matching email lets a signed-in shopper read it.
        $this->detail('600078', session: self::SESSION, email: 'ada@example.test')->assertNotFound()
            ->assertJsonPath('message', 'Order not found.');
    }

    // ------------------------------------------------------------ guests

    public function test_guest_reads_the_order_of_their_session_in_the_frontend_format(): void
    {
        $this->order('600078', sessionId: self::SESSION);

        $this->detail('600078', session: self::SESSION)->assertOk()->assertJsonPath('data.orderNumber', '600078');
        // Surrounding whitespace and quotes are normalized, never otherwise changed.
        $this->detail('600078', session: '  "' . self::SESSION . '" ')->assertOk();
    }

    public function test_guest_cannot_read_another_sessions_order(): void
    {
        $this->order('600078', sessionId: self::SESSION);

        $this->detail('600078', session: 'another-guest-session')->assertNotFound();
        $this->detail('600078')->assertNotFound(); // no credential at all
    }

    public function test_legacy_guest_reads_the_order_by_billing_email(): void
    {
        $this->order('600078', sessionId: null, email: '  Ada@Example.TEST ');

        $this->detail('600078', email: ' ada@example.test ')->assertOk()->assertJsonPath('data.orderNumber', '600078');
        $this->detail('600078', email: 'ADA@EXAMPLE.TEST')->assertOk();
        $this->detail('600078', email: 'someone@example.test')->assertNotFound();
    }

    public function test_guest_with_session_and_email_needs_only_one_valid_credential(): void
    {
        $this->order('600078', sessionId: self::SESSION, email: 'ada@example.test');

        $this->detail('600078', session: 'another-guest-session', email: 'ada@example.test')->assertOk();
        $this->detail('600078', session: self::SESSION, email: 'someone@example.test')->assertOk();
        $this->detail('600078', session: 'another-guest-session', email: 'someone@example.test')->assertNotFound();
    }

    public function test_older_order_without_a_session_is_found_by_email_while_the_frontend_sends_its_session(): void
    {
        // Placed before guest sessions were saved: session_id is NULL.
        $this->order('600078', sessionId: null, email: 'ada@example.test');

        // The storefront always sends X-Session-ID; the email still identifies the order.
        $this->detail('600078', session: self::SESSION, email: 'ada@example.test')->assertOk();
        // The session alone cannot.
        $this->detail('600078', session: self::SESSION)->assertNotFound();
    }

    public function test_order_saved_with_a_quoted_legacy_session_value_is_found_by_that_session(): void
    {
        // Before place-order normalized the header it stored it as sent.
        $this->order('600078', sessionId: '"' . self::SESSION . '"');

        $this->detail('600078', session: self::SESSION)->assertOk();
    }

    // ------------------------------------------------------------ scope

    public function test_another_stores_order_is_never_returned(): void
    {
        $this->order('600078', sessionId: self::SESSION, email: 'ada@example.test', storeId: self::OTHER_STORE_ID);
        // Same number under the registry id: store identity is legacy_store_id only.
        $this->order('600079', sessionId: self::SESSION, storeId: self::REGISTRY_ID);

        $this->detail('600078', session: self::SESSION, email: 'ada@example.test')->assertNotFound();
        $this->detail('600079', session: self::SESSION)->assertNotFound();
    }

    public function test_draft_orders_are_not_returned(): void
    {
        $this->order('600078', sessionId: self::SESSION, email: 'ada@example.test', isDraft: true);

        $this->detail('600078', session: self::SESSION, email: 'ada@example.test')->assertNotFound();
    }

    public function test_lookup_is_by_public_order_number_not_internal_id(): void
    {
        $id = $this->order('600078', sessionId: self::SESSION);
        $this->assertNotSame('600078', (string) $id);

        $this->detail((string) $id, session: self::SESSION)->assertNotFound();
        $this->detail(' 600078 ', session: self::SESSION)->assertOk()
            ->assertJsonPath('data.id', '600078')
            ->assertJsonPath('data.orderNumber', '600078');
    }

    // ------------------------------------------------------------ response

    public function test_currency_display_amounts_overrides_and_calculation_are_unchanged(): void
    {
        $id = $this->order('600078', sessionId: self::SESSION, attributes: [
            'total_amount' => 50, 'shipping_cost' => 12.5,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'display_currency_code' => 'GBP', 'display_currency_symbol' => '£', 'display_exchange_rate' => 0.8,
        ]);
        DB::table('order_cart_item_products')->insert([
            'order_id' => $id, 'product_id' => $this->productId, 'price' => 12.5, 'qty' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // order_calculations.order_id holds the public order number.
        DB::table('order_calculations')->insert([
            'order_id' => 600078, 'store_id' => self::STORE_ID, 'amount_decimal' => 50, 'amount_cents' => 5000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_calculations')->insert([
            'order_id' => $id, 'store_id' => self::STORE_ID, 'amount_decimal' => 999, 'amount_cents' => 99900,
            'created_at' => now()->subMinute(), 'updated_at' => now()->subMinute(),
        ]);

        $data = $this->detail('600078', session: self::SESSION)->assertOk()->json('data');

        $this->assertSame('USD', $data['currencyCode']);
        $this->assertSame('GBP', $data['displayCurrencyCode']);
        $this->assertTrue($data['isDisplayOnlyCurrency']);
        $this->assertSame('0.800000', $data['displayExchangeRate']);
        $this->assertEquals(40.0, $data['displayTotalAmount']);
        $this->assertEquals(10.0, $data['displayShippingCost']);
        $this->assertEquals(50.0, $data['amountDecimal']);
        $this->assertCount(1, $data['products']);
        $this->assertSame(3, (int) $data['products'][0]['quantity']);
        $this->assertSame('12.50', $data['products'][0]['price']);
        $this->assertEquals(10.0, $data['products'][0]['displayPrice']);
    }

    public function test_order_detail_returns_payment_instructions_for_the_order_currency(): void
    {
        DB::table('currencies')->insert([
            $this->currency('EUR', '€', 0.92, 2, default: false),
            $this->currency('PKR', 'Rs', 280, 2, default: false),
        ]);

        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID,
            'method_code' => 'cash_on_delivery',
            'category' => 'offline',
            'display_name' => 'Cash on delivery',
            'is_enabled' => true,
            'is_configured' => true,
            'available_countries' => json_encode(['countries' => [], 'all_countries' => true]),
            'available_currencies' => json_encode(['*']),
            'configuration' => json_encode(['currencySettings' => [
                'PKR' => [
                    'isEnabled' => true, 'isConfigured' => true,
                    'available_countries' => ['countries' => [], 'all_countries' => true],
                    'delivery_information' => 'PKR payment instructions',
                ],
                'USD' => [
                    'isEnabled' => true, 'isConfigured' => true,
                    'available_countries' => ['countries' => [], 'all_countries' => true],
                    'delivery_information' => 'USD payment instructions',
                ],
                'EUR' => [
                    'isEnabled' => true, 'isConfigured' => true,
                    'available_countries' => ['countries' => ['AF'], 'all_countries' => false],
                    'delivery_information' => 'EUR payment instructions',
                ],
            ]]),
            'credentials' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([
            ['order' => '600081', 'currency' => 'PKR', 'instructions' => 'PKR payment instructions'],
            ['order' => '600082', 'currency' => 'USD', 'instructions' => 'USD payment instructions'],
            ['order' => '600083', 'currency' => 'EUR', 'instructions' => 'EUR payment instructions'],
        ] as $case) {
            $this->order($case['order'], sessionId: self::SESSION, attributes: [
                'currency_code' => $case['currency'],
            ]);
            $order = DB::table('orders')->where('order_number', $case['order'])->first();
            DB::table('billing_information')->where('id', $order->billing_information_id)->update([
                'payment_method' => 'Cash on delivery',
                'country' => $case['currency'] === 'EUR' ? 'AF' : 'US',
            ]);

            $data = $this->detail($case['order'], session: self::SESSION)->assertOk()
                ->assertJsonPath('data.orderNumber', $case['order'])
                ->json('data');

            $this->assertSame('cash_on_delivery', $data['paymentMethod']['code']);
            $this->assertSame($case['currency'], $data['paymentMethod']['currencyCode']);
            $this->assertTrue($data['paymentMethod']['isAvailable']);
            $this->assertSame($case['instructions'], $data['paymentMethod']['deliveryInformation']);
        }

        // Restrictions use the saved shipping/destination country; billing data
        // is the persisted per-order checkout destination in this schema.
        $orderId = $this->order('600084', sessionId: self::SESSION, attributes: ['currency_code' => 'EUR']);
        $order = DB::table('orders')->where('id', $orderId)->first();
        DB::table('billing_information')->where('id', $order->billing_information_id)->update([
            'payment_method' => 'Cash on delivery', 'country' => 'US',
        ]);
        $blocked = $this->detail('600084', session: self::SESSION)->assertOk()->json('data.paymentMethod');
        $this->assertTrue($blocked['isConfigured']);
        $this->assertFalse($blocked['isAvailable']);
        // The order is already placed with this method: the customer still needs the instructions.
        $this->assertSame('EUR payment instructions', $blocked['deliveryInformation']);
    }

    // ------------------------------------------------------------ helpers

    private function detail(string $orderId, ?string $session = null, ?string $email = null)
    {
        $query = http_build_query(array_filter(['orderId' => $orderId, 'email' => $email], fn ($v) => $v !== null));
        $headers = ['X-Store-Hash' => self::STORE_HASH];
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
        int $storeId = self::STORE_ID,
        bool $isDraft = false,
        array $attributes = []
    ): int {
        $billingId = DB::table('billing_information')->insertGetId([
            'store_id' => $storeId, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => $email,
            'address_line_1' => '1 Main Street', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Keep internal ids well away from the order numbers.
        $id = 900 + DB::table('orders')->count() + 1;
        DB::table('orders')->insert($attributes + [
            'id' => $id, 'store_id' => $storeId, 'order_number' => $orderNumber, 'is_draft' => $isDraft ? 1 : 0,
            'user_id' => $userId, 'session_id' => $sessionId, 'billing_information_id' => $billingId,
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

    private function user(string $email): User
    {
        $id = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => $email, 'email' => $email, 'password' => bcrypt('secret123'),
            'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::on('tenant')->findOrFail($id);
    }

    private function currency(string $code, string $symbol, float $rate, int $decimals, bool $default): array
    {
        return [
            'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $symbol, 'decimal_places' => $decimals,
            'exchange_rate' => $rate, 'is_default' => $default, 'is_transactional' => $default, 'enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
