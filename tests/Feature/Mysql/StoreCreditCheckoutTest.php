<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\Order;
use App\Models\OrderRefundPayment;
use App\Models\User;
use App\Services\Refunds\OrderRefundService;
use App\Services\TenantCredentialResolver;
use App\Support\OrderAdjustments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Store credit at checkout, like BigCommerce: order-calculate and
 * place-order with useStoreCredit, the order's store credit, refunds split
 * between the payment and store credit, and the credit given back when the
 * order is cancelled. USD only, so no currency API is called.
 *
 * @group mysql
 */
class StoreCreditCheckoutTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const FLAT_ID = 41; // flat 10.00 per order
    private const DEST = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'];
    private const HEADERS = ['X-Store-Hash' => 'store-abcdefghijkl', 'X-Session-ID' => 'store-credit-session'];

    private int $currencyId;
    private int $widgetId; // 25.00
    private int $customerId;
    private User $shopper;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'email' => 'sales@alpha.example', 'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $this->currencyId = DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$', 'exchange_rate' => 1,
            'decimal_places' => 2, 'enabled' => true, 'is_default' => true, 'is_transactional' => true,
        ] + $stamps);
        $this->widgetId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'weight' => 1, 'current_stock' => 50,
        ] + $stamps);
        $zoneId = DB::table('shipping_zones')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => json_encode(['US']), 'is_active' => true, 'handling_fee_type' => 'none',
        ] + $stamps);
        DB::table('shipping_methods')->insert([
            'id' => self::FLAT_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate',
            'display_name' => 'Standard', 'is_active' => true, 'flat_rate_amount' => 10, 'flat_rate_type' => 'per_order',
        ] + $stamps);
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
        ] + $stamps);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode([]),
        ] + $stamps);

        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
            'store_credit' => 20,
        ] + $stamps);
        $this->shopper = User::on('tenant')->findOrFail(DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
        ] + $stamps));
        Sanctum::actingAs($this->shopper);
    }

    public function test_without_use_store_credit_the_checkout_is_priced_as_before(): void
    {
        $data = $this->calculate();
        $this->assertEquals(35, $data['amount']);
        $this->assertEquals(20, $data['storeCreditAvailable']);
        $this->assertEquals(0, $data['storeCreditAmount']);
        $this->assertFalse($data['useStoreCredit']);

        $this->place(3500)->assertOk()->assertJsonPath('status', true);
        $this->assertNull(DB::table('orders')->value('store_credit_amount'));
        $this->assertEquals(20, $this->balance());
        $this->assertSame(0, DB::table('customer_store_credit_transactions')->count());
    }

    public function test_store_credit_pays_part_of_the_order_like_bigcommerce(): void
    {
        // 25 + 10 shipping = 35; store credit 20 leaves 15 to pay.
        $data = $this->calculate(['useStoreCredit' => true]);
        $this->assertEquals(15, $data['amount']);
        $this->assertEquals(20, $data['storeCreditAmount']);
        $this->assertTrue($data['useStoreCredit']);
        $this->assertEquals(20, $this->balance(), 'order-calculate never takes the balance');

        $this->place(1500, ['useStoreCredit' => true])->assertOk()->assertJsonPath('status', true);
        $order = Order::query()->firstOrFail();
        $this->assertEquals(15, (float) $order->total_amount);
        $this->assertEquals(20, (float) $order->store_credit_amount);
        $this->assertSame('Awaiting Payment', $order->status);
        $this->assertEquals(0, $this->balance());

        $row = DB::table('customer_store_credit_transactions')->first();
        $this->assertSame('redeemed', $row->event);
        $this->assertEquals(-20, (float) $row->amount);
        $this->assertSame($order->id, (int) $row->order_id);
        $this->assertTrue(DB::table('order_timelines')->where('order_id', $order->id)->where('event_type', 'store_credit_redeemed')->exists());

        $adjustments = OrderAdjustments::for($order->load('billingInformation'), 2);
        $this->assertEquals(20, $adjustments['storeCreditAmount']);
        $this->assertSame('Cash on delivery / Store Credit ($20.00)', $adjustments['paymentMethodDisplay']);
    }

    public function test_store_credit_covering_the_whole_order_needs_no_payment(): void
    {
        DB::table('customers')->where('id', $this->customerId)->update(['store_credit' => 50]);

        $data = $this->calculate(['useStoreCredit' => true]);
        $this->assertEquals(0, $data['amount']);
        $this->assertEquals(35, $data['storeCreditAmount']);

        $this->place(0, ['useStoreCredit' => true, 'paymentMethod' => 'Store Credit', 'paymentMethodCode' => 'store_credit'])
            ->assertOk()->assertJsonPath('status', true);
        $order = Order::query()->with('billingInformation')->firstOrFail();
        $this->assertSame('Awaiting Fulfillment', $order->status);
        $this->assertEquals(0, (float) $order->total_amount);
        $this->assertEquals(35, (float) $order->store_credit_amount);
        $this->assertSame('Store Credit', $order->billingInformation->payment_method);
        $this->assertEquals(15, $this->balance());
    }

    /** As BigCommerce ("Store credit in default currency"): a GBP checkout cannot use the USD credit. */
    public function test_store_credit_works_only_in_the_default_currency(): void
    {
        $gbpId = DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'name' => 'GBP', 'symbol' => '£', 'exchange_rate' => 0.8,
            'decimal_places' => 2, 'enabled' => true, 'is_default' => false, 'is_transactional' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customers')->where('id', $this->customerId)->update(['store_credit' => 50]);
        $currency = ['selectedCurrency' => ['id' => $gbpId, 'exchangeRate' => 0.8]];

        // 25 + 10 shipping = 35 USD = 28 GBP, all of it still to pay.
        $data = $this->calculate($currency + ['useStoreCredit' => true]);
        $this->assertEquals(0, $data['storeCreditAvailable']);
        $this->assertEquals(0, $data['storeCreditAmount']);
        $this->assertFalse($data['useStoreCredit']);
        $this->assertEquals(28, $data['amount']);
        $this->assertEquals(50, $data['storeCreditBalance']);
        $this->assertSame('USD', $data['storeCreditCurrencyCode']);

        // The store credit method cannot pay a GBP order either.
        $this->place(0, $currency + [
            'useStoreCredit' => true, 'shippingCost' => 8, 'paymentMethod' => 'Store Credit', 'paymentMethodCode' => 'store_credit',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertEquals(50, $this->balance());

        // In USD (the default) the same customer uses it.
        $usd = $this->calculate(['useStoreCredit' => true]);
        $this->assertEquals(35, $usd['storeCreditAmount']);
        $this->assertEquals(0, $usd['amount']);
    }

    /** As live BigCommerce (INR display-only): charged in the default currency, so the credit applies, shown converted. */
    public function test_a_display_only_currency_uses_the_store_credit(): void
    {
        $inrId = DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => 'INR', 'name' => 'INR', 'symbol' => '₹', 'exchange_rate' => 100,
            'decimal_places' => 2, 'enabled' => true, 'is_default' => false, 'is_transactional' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->calculate(['selectedCurrency' => ['id' => $inrId, 'exchangeRate' => 100], 'useStoreCredit' => true]);
        $this->assertTrue($data['isDisplayOnlyCurrency']);
        $this->assertEquals(20, $data['storeCreditAmount']);
        $this->assertEquals(2000, $data['displayStoreCreditAmount']);
        $this->assertEquals(15, $data['amount']);
        $this->assertEquals(1500, $data['displayAmountDecimal']);
    }

    public function test_order_detail_shows_the_store_credit_used_and_the_balance_left(): void
    {
        DB::table('customers')->where('id', $this->customerId)->update(['store_credit' => 50]);
        $this->place(0, ['useStoreCredit' => true, 'paymentMethod' => 'Store Credit', 'paymentMethodCode' => 'store_credit'])->assertOk();
        $order = Order::query()->firstOrFail();

        $response = $this->getJson('/api/web/orders/order-detail?orderId=' . $order->order_number, self::HEADERS);
        $this->assertSame(200, $response->status(), $response->getContent());
        $data = $response->json('data');
        $this->assertEquals(35, $data['storeCreditAmount']);
        $this->assertEquals(35, $data['displayStoreCreditAmount']);
        $this->assertEquals(35, $data['storeCreditUsedDefaultCurrency']);
        $this->assertEquals(15, $data['storeCreditBalance']);
        $this->assertEquals(15, (float) $data['customer']['storeCredit']);
        $this->assertSame('USD', $data['storeCreditCurrencyCode']);
        $this->assertSame('$', $data['storeCreditCurrencySymbol']);
    }

    public function test_order_detail_of_an_order_without_store_credit_shows_zero(): void
    {
        $this->place(3500)->assertOk();
        $order = Order::query()->firstOrFail();

        $data = $this->getJson('/api/web/orders/order-detail?orderId=' . $order->order_number, self::HEADERS)->assertOk()->json('data');
        $this->assertEquals(0, $data['storeCreditAmount']);
        $this->assertEquals(0, $data['storeCreditUsedDefaultCurrency']);
        $this->assertEquals(20, $data['storeCreditBalance']);
    }

    public function test_the_store_credit_method_needs_a_total_of_zero(): void
    {
        $this->place(1500, ['useStoreCredit' => true, 'paymentMethod' => 'Store Credit', 'paymentMethodCode' => 'store_credit'])
            ->assertStatus(422)->assertJsonPath('reason', 'payment_required');
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertEquals(20, $this->balance());
    }

    public function test_a_balance_spent_meanwhile_stops_the_order(): void
    {
        $this->assertEquals(15, $this->calculate(['useStoreCredit' => true])['amount']);
        DB::table('customers')->where('id', $this->customerId)->update(['store_credit' => 5]);

        $this->place(1500, ['useStoreCredit' => true])->assertStatus(422);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertEquals(5, $this->balance());
    }

    public function test_a_guest_never_uses_store_credit(): void
    {
        $this->app['auth']->forgetGuards();
        $response = $this->postJson('/api/web/orders/order-calculate', $this->body(['useStoreCredit' => true]), self::HEADERS);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertEquals(3500, $response->json('data.amount'));
        $this->assertEquals(0, $response->json('data.storeCreditAvailable'));
    }

    public function test_a_full_refund_splits_into_the_payment_and_store_credit(): void
    {
        $this->place(1500, ['useStoreCredit' => true])->assertOk();
        $order = Order::query()->firstOrFail();
        $order->update(['status' => 'Completed']);

        $refunds = app(OrderRefundService::class);
        $state = $refunds->state($order->fresh());
        $this->assertEquals(35, (float) (string) $state['availableFunds'], 'The store credit part is refundable too');

        $refunds->create($order->fresh(), [
            'allRemaining' => true,
            'payments' => [
                ['providerId' => OrderRefundPayment::PROVIDER_OFFLINE, 'amount' => 15],
                ['providerId' => OrderRefundPayment::PROVIDER_STORE_CREDIT, 'amount' => 20],
            ],
        ]);
        $this->assertEquals(20, $this->balance());
        $this->assertSame('refunded', DB::table('customer_store_credit_transactions')->orderByDesc('id')->value('event'));
        $this->assertEquals(0, (float) (string) $refunds->state($order->fresh())['availableFunds']);
    }

    /** As BigCommerce (checked live, order #235): only a refund returns the credit. */
    public function test_cancelling_the_order_does_not_give_the_store_credit_back(): void
    {
        $this->place(1500, ['useStoreCredit' => true])->assertOk();
        $order = Order::query()->firstOrFail();
        $this->assertEquals(0, $this->balance());

        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::on('tenant')->findOrFail($adminId), 'sanctum');
        $response = app(OrderController::class)->updateOrderStatus(
            $this->request('PATCH', '/x', ['status' => 'Cancelled']), (string) $order->order_number
        );

        $this->assertSame(200, $response->status());
        $this->assertSame('Cancelled', $order->fresh()->status);
        $this->assertEquals(0, $this->balance());
        $this->assertEquals(20, (float) $order->fresh()->store_credit_amount, 'The order still shows the store credit it used');
    }

    private function balance(): float
    {
        return (float) DB::table('customers')->where('id', $this->customerId)->value('store_credit');
    }

    private function body(array $extra = []): array
    {
        return $extra + [
            'products' => [['product_id' => $this->widgetId, 'quantity' => 1]],
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'method_id' => self::FLAT_ID, 'destination' => self::DEST,
        ];
    }

    private function calculate(array $extra = []): array
    {
        $response = $this->postJson('/api/web/orders/order-calculate', $this->body($extra), self::HEADERS);
        $this->assertSame(200, $response->status(), $response->getContent());

        $data = $response->json('data');
        $data['amount'] /= 100;

        return $data;
    }

    private function place(int $cents, array $extra = [])
    {
        return $this->postJson('/api/web/orders/place-order', $this->body($extra + [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
        ]) + [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            'amount' => $cents, 'shippingCost' => 10,
        ], self::HEADERS + ['Idempotency-Key' => uniqid('store-credit-', true)]);
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
