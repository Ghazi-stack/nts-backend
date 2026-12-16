<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\FedEx\CheckoutShippingController;
use App\Http\Controllers\api\Web\CartController;
use App\Http\Controllers\api\Web\OrderController;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Shipping settings through the real web flows on MySQL 8.4: checkout rates
 * (established snake_case response), saving the selected cart rate, order calculate (single and
 * multi-destination). Zone handling fee, fixed-shipping products, free
 * shipping minimum, discounted subtotal (coupon) and the same quote in every
 * flow. USD only, so no currency API is called.
 *
 * @group mysql
 */
class ShippingSettingsCheckoutFlowTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const FLAT_ID = 41;   // flat 12.50 per order
    private const FREE_ID = 42;   // free shipping, minimum 30
    private const DEST = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'];

    private int $currencyId;
    private int $widgetId;    // 25.00, 1 lb
    private int $fixedId;     // 10.00, fixed shipping 3.00
    private User $shopper;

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
        $this->widgetId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'weight' => 1, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->fixedId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Poster', 'price' => 10, 'weight' => 1, 'current_stock' => 10,
            'fixed_shipping_cost' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $zoneId = DB::table('shipping_zones')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => json_encode(['US']), 'is_active' => true,
            'handling_fee_type' => 'single', 'handling_fee_amount' => 2, 'handling_fee_amount_type' => 'fixed',
            'show_handling_fee_separately' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipping_methods')->insert([
            ['id' => self::FLAT_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate',
                'display_name' => 'Standard', 'is_active' => true, 'flat_rate_amount' => 12.50, 'flat_rate_type' => 'per_order',
                'free_shipping_min_order' => null, 'use_discounted_subtotal' => false, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::FREE_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'free_shipping',
                'display_name' => 'Free', 'is_active' => true, 'flat_rate_amount' => null, 'flat_rate_type' => null,
                'free_shipping_min_order' => 30, 'use_discounted_subtotal' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shopperId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->shopper = User::on('tenant')->findOrFail($shopperId);
        Sanctum::actingAs($this->shopper);
    }

    public function test_rates_saved_rate_and_order_calculate_apply_the_same_settings(): void
    {
        $this->cart([[$this->widgetId, 1], [$this->fixedId, 1]]); // subtotal 35

        // Checkout rates (established snake_case contract): flat 12.50 + fixed 3 + handling 2.
        $rates = app(CheckoutShippingController::class)->getRates($this->request('POST', '/x', [
            'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '93313'],
        ]));
        $this->assertSame(200, $rates->status(), $rates->getContent());
        $flat = $this->rateFor($rates->getData(true)['data']['rates']['rates'], self::FLAT_ID);
        $this->assertEquals(17.5, $flat['total_charge']);
        // The breakdown is kept with orders, not added to this response.
        $this->assertArrayNotHasKey('breakdown', $flat);
        $this->assertArrayNotHasKey('handling_fee', $flat);
        // Free shipping (35 >= 30) covers the fixed-cost product too (exclude_fixed_shipping_products off): no shipping charge, plus the zone handling fee.
        $freeRate = $this->rateFor($rates->getData(true)['data']['rates']['rates'], self::FREE_ID);
        $this->assertEquals(2, $freeRate['total_charge']);
        $this->assertSame('free_shipping', $freeRate['method_type']);
        $this->assertEquals(0, $freeRate['shippingCharge']);
        $this->assertEquals(2, $freeRate['handlingFee']);

        // Saving the selected rate stores the server total, not the client's.
        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'countryCode' => 'US', 'state' => 'CA', 'zip' => '93313',
            'rate' => ['methodId' => self::FLAT_ID, 'totalCharge' => 0.01],
        ]));
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $this->assertEquals(17.5, (float) DB::table('cart_shipping_rates')->value('total_charge'));

        // Order calculate quotes the same amount; the fee is not added twice.
        $data = $this->calculate([[$this->widgetId, 1], [$this->fixedId, 1]], self::FLAT_ID);
        $this->assertEquals(17.5, $data['shippingCost']);
        $this->assertEquals(52.5, $data['amountDecimal']); // 35 + 17.50
        // matchedRate: camelCase keys only, no record-only breakdown keys;
        // the display split (shippingCharge, handlingFee,
        // showHandlingFeeSeparately) is part of the rate.
        $this->assertSame(['currency', 'deliveryDate', 'displayName', 'handlingFee', 'isFedex', 'methodId', 'methodType', 'serviceType', 'shippingCharge', 'showHandlingFeeSeparately', 'totalCharge', 'transitDays'],
            collect(array_keys($data['matchedRate']))->sort()->values()->all());
    }

    public function test_calculate_uses_the_real_subtotal_for_free_shipping_thresholds(): void
    {
        // 25 < 30: free shipping is not offered (calculate used to double
        // the order total to 50 and offer it).
        $response = app(OrderController::class)->calculate($this->calculateRequest([[$this->widgetId, 1]], self::FREE_ID));
        $this->assertSame(422, $response->status(), $response->getContent());

        $this->assertEquals(14.5, $this->calculate([[$this->widgetId, 1]], self::FLAT_ID)['shippingCost']);
    }

    public function test_discounted_subtotal_method_sees_the_coupon_item_discount(): void
    {
        $couponId = DB::table('coupon_code')->insertGetId([
            'store_id' => self::STORE_ID, 'couponCode' => 'SAVE10', 'discountType' => 'per_total_discount',
            'discountAmount' => 10, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $lines = [[$this->widgetId, 1], [$this->fixedId, 1]]; // 35, minus 10 => 25 < 30

        // Without the coupon free shipping applies (the zone fee only); with it, it does not.
        $this->assertEquals(2, $this->calculate($lines, self::FREE_ID)['shippingCost']);
        $response = app(OrderController::class)->calculate($this->calculateRequest($lines, self::FREE_ID, [
            'coupon' => ['id' => $couponId, 'couponCode' => 'SAVE10'],
        ]));
        $this->assertSame(422, $response->status(), $response->getContent());

        // The checkout estimate sees it too when the coupon code is sent.
        $this->cart($lines);
        $rates = app(CheckoutShippingController::class)->getRates($this->request('POST', '/x', [
            'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '93313'], 'couponCode' => 'SAVE10',
        ]))->getData(true)['data']['rates']['rates'];
        $this->assertNull($this->rateFor($rates, self::FREE_ID, false));
        $this->assertNotNull($this->rateFor($rates, self::FLAT_ID, false), 'The flat method does not use the discounted subtotal.');
    }

    public function test_multi_destination_quotes_each_shipment_with_its_own_fee_and_products(): void
    {
        $response = app(OrderController::class)->calculate($this->request('POST', '/api/web/orders/order-calculate', [
            'isMultiAddress' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'destinations' => [
                ['methodId' => self::FLAT_ID, 'destination' => self::DEST, 'shippingCost' => 0,
                    'products' => [['product_id' => $this->widgetId, 'quantity' => 1]]],
                ['methodId' => self::FREE_ID, 'destination' => self::DEST, 'shippingCost' => 0,
                    'products' => [['product_id' => $this->widgetId, 'quantity' => 1], ['product_id' => $this->fixedId, 'quantity' => 1]]],
            ],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());
        // 12.50 + 2 fee ; free (35 >= 30) covers the fixed-cost product too
        // (exclude_fixed_shipping_products is off): 0 + its own 2 fee
        $this->assertEquals(16.5, $response->getData(true)['data']['shippingCost']);
    }

    public function test_placed_order_keeps_the_quoted_shipping_breakdown_after_settings_change(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode(['delivery_information' => 'Pay the courier.']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/web/orders/place-order', [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            'isMultiAddress' => false,
            'amount' => 5250,          // 35 + 17.50
            'shippingCost' => 0.01,    // ignored: the server quote is charged
            'method_id' => self::FLAT_ID,
            'destination' => self::DEST,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->widgetId, 'quantity' => 1], ['product_id' => $this->fixedId, 'quantity' => 1]],
        ], ['X-Store-Hash' => 'store-abcdefghijkl', 'X-Session-ID' => 'shipping-guest-session', 'Idempotency-Key' => 'shipping-snapshot-1']);
        $response->assertOk()->assertJsonPath('status', true);

        $order = DB::table('orders')->first();
        $this->assertEquals(17.5, (float) $order->shipping_cost);
        $snapshot = json_decode((string) DB::table('billing_information')->where('id', $order->billing_information_id)->value('shipping_data'), true);
        $this->assertSame('Standard', $snapshot['display_name']);
        $this->assertSame(self::FLAT_ID, (int) $snapshot['method_id']);
        $this->assertEquals(17.5, $snapshot['total_charge']);
        $this->assertEquals(15.5, $snapshot['shipping_charge']);
        $this->assertEquals(2, $snapshot['handling_fee']);
        $this->assertTrue($snapshot['show_handling_fee_separately']);
        $this->assertEquals(['method_charge' => 12.5, 'fixed_product_charge' => 3, 'handling_fee' => 2], $snapshot['breakdown']);

        // Later settings changes do not touch the placed order.
        DB::table('shipping_zones')->update(['handling_fee_amount' => 9]);
        DB::table('shipping_methods')->where('id', self::FLAT_ID)->update(['flat_rate_amount' => 99]);
        DB::table('products')->where('id', $this->fixedId)->update(['fixed_shipping_cost' => 50]);

        $this->assertEquals(17.5, (float) DB::table('orders')->where('id', $order->id)->value('shipping_cost'));
        $billing = \App\Models\BillingInformation::query()->findOrFail($order->billing_information_id);
        $this->assertSame($snapshot, $billing->shipping_data);
        // Existing readers still get the label (API contract: a string).
        $this->assertSame('Standard', (new \App\Http\Resources\BillingInformationResource($billing))->toArray(request())['shippingData']);
        $this->assertSame('Standard', \App\Services\TransactionalEmailContext::shippingMethodLabel($billing));
    }

    public function test_dashboard_order_charges_a_matched_free_quote_not_the_client_cost(): void
    {
        DB::table('shipping_zones')->update(['handling_fee_type' => 'none']);
        $this->actingAs($this->admin(), 'sanctum');

        $response = $this->dashboardDraft([
            'products' => [['product_id' => $this->widgetId, 'quantity' => 2]], // 50 >= 30
            'method_id' => self::FREE_ID,
            'destination' => self::DEST,
            'shippingMethod' => ['provider' => 'free_shipping', 'cost' => 9.99, 'display_name' => 'Free'],
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());

        $draft = DB::table('orders')->where('is_draft', 1)->first();
        $this->assertEquals(0.0, (float) $draft->shipping_cost, 'The client cost replaced a free server quote.');
        $snapshot = json_decode((string) DB::table('billing_information')->where('id', $draft->billing_information_id)->value('shipping_data'), true);
        $this->assertSame('Free', $snapshot['display_name']);
        $this->assertEquals(0, $snapshot['total_charge']);
        $this->assertEquals(['method_charge' => 0, 'fixed_product_charge' => 0, 'handling_fee' => 0], $snapshot['breakdown']);
    }

    public function test_estimates_use_the_current_cart_and_the_active_drafts_manual_discount(): void
    {
        // Normal cart: one widget (25). A draft quote's rows must not mix in.
        $this->cart([[$this->widgetId, 1]]);
        DB::table('carts')->insert([
            ['store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->widgetId, 'quantity' => 1,
                'isdraftcart' => 1, 'quote_token' => 'old-draft', 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->fixedId, 'quantity' => 1,
                'isdraftcart' => 1, 'quote_token' => 'old-draft', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $rates = $this->rates();
        $this->assertEquals(14.5, $this->rateFor($rates, self::FLAT_ID)['total_charge'], 'Draft rows were mixed into the normal cart estimate.');
        $this->assertNull($this->rateFor($rates, self::FREE_ID, false), '25 < 30: free shipping must not be offered.');

        // A merchant draft (35, manual discount 10 from the staff member's session) becomes the current cart.
        [$staff, $sessionToken] = $this->staffWithDiscountSession(10);
        $this->actingAs($staff, 'sanctum');
        $this->assertSame(200, $this->dashboardDraft([
            'products' => [['product_id' => $this->widgetId, 'quantity' => 1], ['product_id' => $this->fixedId, 'quantity' => 1]],
            'sessionToken' => $sessionToken,
        ])->status());
        $draft = DB::table('orders')->where('is_draft', 1)->first();
        $this->assertEquals(10, (float) $draft->manual_discount);
        $token = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + strlen('quoteToken='));
        $this->assertSame($this->shopper->id, app(\App\Services\DraftQuoteService::class)->decode($token)['user_id']);

        Sanctum::actingAs($this->shopper);
        app(\App\Services\CartContextService::class)->setCurrentDraft(self::STORE_ID, $this->shopper, null, $token);
        DB::table('carts')->where('quote_token', $token)->delete();
        foreach ([$this->widgetId, $this->fixedId] as $productId) {
            DB::table('carts')->insert([
                'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $productId, 'quantity' => 1,
                'isdraftcart' => 1, 'quote_token' => $token, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // 35 - 10 = 25 < 30: the discounted-subtotal free method is not offered
        // (without the manual discount it would be: 35 >= 30), as at placement.
        $rates = $this->rates();
        $this->assertNull($this->rateFor($rates, self::FREE_ID, false), 'The estimate ignored the draft manual discount.');
        $this->assertEquals(17.5, $this->rateFor($rates, self::FLAT_ID)['total_charge']);

        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'countryCode' => 'US', 'state' => 'CA', 'zip' => '93313', 'rate' => ['methodId' => self::FREE_ID],
        ]));
        $this->assertSame(422, $saved->status(), $saved->getContent());
        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'countryCode' => 'US', 'state' => 'CA', 'zip' => '93313', 'rate' => ['methodId' => self::FLAT_ID],
        ]));
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $this->assertEquals(17.5, (float) DB::table('cart_shipping_rates')->latest('id')->value('total_charge'));
    }

    public function test_estimated_freight_is_the_same_amount_from_rates_to_saved_rate_calculate_and_placed_order(): void
    {
        // Estimated Freight Cost by discounted order total: 0 – 29.99 => 9,
        // 30 – 100 => 4 (inclusive); plus the 3.00 fixed-cost product and the
        // zone's single 2.00 handling fee, once.
        $freightId = DB::table('shipping_methods')->insertGetId([
            'shipping_zone_id' => DB::table('shipping_zones')->value('id'), 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate_weight',
            'display_name' => 'Estimated Freight Cost', 'is_active' => true, 'charge_shipping_by' => 'by_order_total',
            'use_discounted_subtotal' => true, 'ranges' => json_encode([['from' => 0, 'up_to' => 29.99, 'cost' => 9], ['from' => 30, 'up_to' => 100, 'cost' => 4]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('coupon_code')->insert([
            'store_id' => self::STORE_ID, 'couponCode' => 'SAVE10', 'discountType' => 'per_total_discount',
            'discountAmount' => 10, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $lines = [[$this->widgetId, 1], [$this->fixedId, 1]]; // 35; with SAVE10 25
        $this->cart($lines);

        // Checkout rates: 4 + 3 + 2 = 9, split for display.
        $rate = $this->rateFor($this->rates(), $freightId);
        $this->assertEquals(9, $rate['total_charge']);
        $this->assertEquals(7, $rate['shippingCharge']);
        $this->assertEquals(2, $rate['handlingFee']);
        $this->assertSame('flat_rate_weight', $rate['method_type']);

        // With the coupon the discounted subtotal (25) is in the first range: 9 + 3 + 2 = 14.
        $withCoupon = app(CheckoutShippingController::class)->getRates($this->request('POST', '/x', [
            'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '93313'], 'couponCode' => 'SAVE10',
        ]))->getData(true)['data']['rates']['rates'];
        $this->assertEquals(14, $this->rateFor($withCoupon, $freightId)['total_charge']);

        // Saved rate: the server quote (not the client's amount).
        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'countryCode' => 'US', 'state' => 'CA', 'zip' => '93313', 'couponCode' => 'SAVE10',
            'rate' => ['methodId' => $freightId, 'totalCharge' => 0.01],
        ]));
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $this->assertEquals(14, (float) DB::table('cart_shipping_rates')->latest('id')->value('total_charge'));

        // Order calculate: the same amounts, with and without the coupon.
        $this->assertEquals(9, $this->calculate($lines, $freightId)['shippingCost']);
        $couponId = (int) DB::table('coupon_code')->where('couponCode', 'SAVE10')->value('id');
        $response = app(OrderController::class)->calculate($this->calculateRequest($lines, $freightId, [
            'coupon' => ['id' => $couponId, 'couponCode' => 'SAVE10'],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertEquals(14, $response->getData(true)['data']['shippingCost']);

        // Placed order: the server quote and its breakdown are persisted.
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode(['delivery_information' => 'Pay the courier.']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson('/api/web/orders/place-order', [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            'isMultiAddress' => false,
            'amount' => 4400,          // 35 + 9
            'shippingCost' => 0.01,    // ignored: the server quote is charged
            'method_id' => $freightId,
            'destination' => self::DEST,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->widgetId, 'quantity' => 1], ['product_id' => $this->fixedId, 'quantity' => 1]],
        ], ['X-Store-Hash' => 'store-abcdefghijkl', 'X-Session-ID' => 'freight-guest-session', 'Idempotency-Key' => 'freight-snapshot-1'])
            ->assertOk()->assertJsonPath('status', true);

        $order = DB::table('orders')->first();
        $this->assertEquals(9, (float) $order->shipping_cost);
        $snapshot = json_decode((string) DB::table('billing_information')->where('id', $order->billing_information_id)->value('shipping_data'), true);
        $this->assertSame($freightId, (int) $snapshot['method_id']);
        $this->assertEquals(['method_charge' => 4, 'fixed_product_charge' => 3, 'handling_fee' => 2], $snapshot['breakdown']);
    }

    // ------------------------------------------------------------ helpers

    private function rates(): array
    {
        $response = app(CheckoutShippingController::class)->getRates($this->request('POST', '/x', [
            'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '93313'],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->getData(true)['data']['rates']['rates'];
    }

    /**
     * A dashboard staff member (central user) with a manual discount session
     * (as order-calculate type "dashboard" start_session creates it): the
     * draft takes its discount from that session, named by sessionToken, not
     * from the request. Returns the staff member and the session token.
     *
     * @return array{0: \App\Models\CentralUser, 1: string}
     */
    private function staffWithDiscountSession(float $amount): array
    {
        $staffId = DB::connection('central')->table('users')->insertGetId([
            'name' => 'Staff', 'email' => 'staff' . uniqid() . '@example.test', 'password' => bcrypt('secret123'),
            'userRole' => 3, 'created_at' => now(), 'updated_at' => now(),
        ]);
        [$token, $hash] = \App\Models\PendingManualDiscount::newToken();
        DB::table('pending_manual_discounts')->insert([
            'token_hash' => $hash, 'store_id' => self::STORE_ID, 'staff_user_id' => $staffId, 'discount_amount' => $amount,
            'currency_code' => 'USD', 'exchange_rate' => 1, 'expires_at' => now()->addHour(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [\App\Models\CentralUser::on('central')->findOrFail($staffId), $token];
    }

    private function admin(): User
    {
        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin' . uniqid() . '@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::on('tenant')->findOrFail($adminId);
    }

    /** Dashboard "existing customer" order for the shopper, saved as a draft (no payment). */
    private function dashboardDraft(array $payload)
    {
        $request = $this->request('POST', '/api/dashboard/orders/existing-customer', $payload + [
            'customerId' => $this->shopper->customer_id,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            ],
        ]);

        return app(OrderController::class)->storeFromDashboard($request);
    }

    private function cart(array $lines): void
    {
        DB::table('carts')->delete();
        foreach ($lines as [$productId, $quantity]) {
            DB::table('carts')->insert([
                'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $productId,
                'quantity' => $quantity, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function calculateRequest(array $lines, int $methodId, array $extra = []): Request
    {
        return $this->request('POST', '/api/web/orders/order-calculate', $extra + [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => array_map(fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1]], $lines),
            'method_id' => $methodId,
            'destination' => self::DEST,
        ]);
    }

    private function calculate(array $lines, int $methodId): array
    {
        $response = app(OrderController::class)->calculate($this->calculateRequest($lines, $methodId));
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->getData(true)['data'];
    }

    private function rateFor(array $rates, int $methodId, bool $required = true): ?array
    {
        foreach ($rates as $rate) {
            if ((int) $rate['method_id'] === $methodId) {
                return $rate;
            }
        }
        if ($required) {
            $this->fail("No rate for method {$methodId}: " . json_encode($rates));
        }

        return null;
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
