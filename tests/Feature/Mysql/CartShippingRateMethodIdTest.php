<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\CartController;
use App\Http\Controllers\api\Web\OrderController;
use App\Models\User;
use App\Services\CartContextService;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Saved cart / draft shipping rates (GET web/cart/get/shipping-by-rate)
 * return method_id: the shipping_methods.id the rate was chosen from, which
 * order-calculate matches against the store's live rates. Never the
 * cart_shipping_rates record id, never inferred from service_type.
 *
 * Fixture ids are chosen so the shipping rate record id and the method id
 * differ, and another store's method exists.
 *
 * @group mysql
 */
class CartShippingRateMethodIdTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const METHOD_ID = 41;        // this store's flat-rate method
    private const OTHER_METHOD_ID = 99;  // another store's method

    private int $currencyId;
    private int $productId;
    private int $customerId;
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
        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // US zone with one flat-rate method (12.50) for this store, and a
        // method belonging to another store.
        $zoneId = DB::table('shipping_zones')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => json_encode(['US']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipping_methods')->insert([
            ['id' => self::METHOD_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate',
                'display_name' => 'Standard', 'is_active' => true, 'flat_rate_amount' => 12.50, 'flat_rate_type' => 'per_order',
                'created_at' => now(), 'updated_at' => now()],
            ['id' => self::OTHER_METHOD_ID, 'shipping_zone_id' => $zoneId, 'store_id' => 5, 'method_type' => 'flat_rate',
                'display_name' => 'Other store', 'is_active' => true, 'flat_rate_amount' => 1, 'flat_rate_type' => 'per_order',
                'created_at' => now(), 'updated_at' => now()],
        ]);
        // Push cart_shipping_rates ids well away from the method id.
        DB::statement('ALTER TABLE cart_shipping_rates AUTO_INCREMENT = 296');

        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shopperId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->shopper = User::on('tenant')->findOrFail($shopperId);
    }

    public function test_normal_cart_rate_saves_and_returns_the_method_id_that_order_calculate_uses(): void
    {
        Sanctum::actingAs($this->shopper);
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/api/web/cart/add/shipping-by-rate', [
            'country' => 'US', 'state' => 'CA', 'city' => 'Bakersfield', 'zip' => '93313',
            'rate' => ['method_id' => self::METHOD_ID, 'service_type' => 'flat_rate', 'method_type' => 'flat_rate', 'total_charge' => 12.5],
        ]));
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $this->assertSame(self::METHOD_ID, $saved->getData(true)['data']['method_id']);

        $fetched = app(CartController::class)->getShippingRate($this->request('GET', '/api/web/cart/get/shipping-by-rate'))->getData(true)['data'];
        $this->assertSame(self::METHOD_ID, $fetched['method_id']);
        $this->assertSame(self::METHOD_ID, $fetched['rate']['method_id']);
        $this->assertNotSame($fetched['id'], $fetched['method_id'], 'Not the shipping rate record id.');
        // Existing fields unchanged.
        foreach (['id', 'storeId', 'cartIds', 'country', 'state', 'city', 'zip'] as $key) {
            $this->assertArrayHasKey($key, $fetched);
        }
        // Existing rate keys first; the currency of the amount is added.
        $this->assertSame(
            ['method_id', 'service_type', 'method_type', 'total_charge', 'currency', 'chargeTotal', 'chargeCurrency'],
            array_slice(array_keys($fetched['rate']), 0, 7)
        );
        // camelCase aliases appended after the existing keys (same values),
        // then the total_charge split (shipping charge / handling fee).
        $this->assertSame(['methodId', 'serviceType', 'methodType', 'totalCharge', 'shippingCharge', 'handlingFee', 'showHandlingFeeSeparately'], array_slice(array_keys($fetched['rate']), 7));
        $this->assertSame(self::METHOD_ID, $fetched['methodId']);

        $this->assertOrderCalculateMatches($fetched['method_id']);
    }

    public function test_dashboard_draft_rate_returns_the_selected_method_id_for_order_calculate(): void
    {
        $adminId = DB::connection('central')->table('users')->insertGetId([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => bcrypt('secret123'), 'userRole' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::on('central')->findOrFail($adminId), 'sanctum');

        // Dashboard draft with the merchant's chosen rate (as in the report:
        // service_type "custom", method_type "FEDEX_GROUND").
        $request = $this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->customerId,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'method_id' => self::METHOD_ID,
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'],
            'shippingMethod' => ['service_type' => 'custom', 'method_type' => 'FEDEX_GROUND', 'cost' => 23.28],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Test Street', 'city' => 'Karachi', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            ],
        ]);
        $created = app(OrderController::class)->storeFromDashboard($request);
        $this->assertSame(200, $created->status(), $created->getContent());

        $rateRow = DB::table('cart_shipping_rates')->first();
        $this->assertNotNull($rateRow->quote_token);
        $this->assertSame(self::METHOD_ID, (int) $rateRow->shipping_method_id);

        // The shopper opens the saved quote: the draft becomes the current context.
        app(CartContextService::class)->setCurrentDraft(self::STORE_ID, $this->shopper, null, $rateRow->quote_token);
        Sanctum::actingAs($this->shopper);

        $fetched = app(CartController::class)->getShippingRate($this->request('GET', '/api/web/cart/get/shipping-by-rate'))->getData(true)['data'];
        $this->assertSame((int) $rateRow->id, $fetched['id']);
        $this->assertSame(self::METHOD_ID, $fetched['method_id']);
        $this->assertSame(self::METHOD_ID, $fetched['rate']['method_id']);
        $this->assertNotSame($fetched['id'], $fetched['method_id'], 'Not the shipping rate record id.');

        $this->assertOrderCalculateMatches($fetched['method_id']);
    }

    public function test_a_method_of_another_store_is_rejected_and_legacy_rows_return_null(): void
    {
        Sanctum::actingAs($this->shopper);
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([self::OTHER_METHOD_ID, 123456] as $methodId) {
            $rejected = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
                'country' => 'US', 'state' => 'CA', 'zip' => '93313',
                'method_id' => $methodId, 'service_type' => 'flat_rate', 'method_type' => 'flat_rate', 'total_charge' => 1,
            ]));
            $this->assertSame(422, $rejected->status(), (string) $methodId);
        }
        $this->assertSame(0, DB::table('cart_shipping_rates')->count());

        // Without a method the server cannot price the rate: rejected, nothing saved.
        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'country' => 'US', 'state' => 'CA', 'zip' => '93313',
            'service_type' => 'flat_rate', 'method_type' => 'flat_rate', 'total_charge' => 12.5,
        ]));
        $this->assertSame(422, $saved->status(), $saved->getContent());
        $this->assertSame(0, DB::table('cart_shipping_rates')->count());

        // A legacy row saved before methods were required: no id is invented.
        $cartId = (int) DB::table('carts')->value('id');
        DB::table('cart_shipping_rates')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'cart_ids' => json_encode([$cartId]),
            'country' => 'US', 'state' => 'CA', 'zip' => '93313', 'service_type' => 'flat_rate',
            'method_type' => 'flat_rate', 'total_charge' => 12.5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $fetched = app(CartController::class)->getShippingRate($this->request('GET', '/x'))->getData(true)['data'];
        $this->assertNull($fetched['method_id']);
        $this->assertNull($fetched['rate']['method_id']);
    }

    public function test_camel_case_rate_from_the_checkout_rates_api_is_accepted(): void
    {
        Sanctum::actingAs($this->shopper);
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // A rate object exactly as GET checkout rates returns it (camelCase).
        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'countryCode' => 'US', 'state' => 'CA', 'zip' => '93313',
            'rate' => ['methodId' => self::METHOD_ID, 'serviceType' => 'flat_rate', 'methodType' => 'flat_rate', 'totalCharge' => 0.01],
        ]));
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $row = DB::table('cart_shipping_rates')->first();
        $this->assertSame(self::METHOD_ID, (int) $row->shipping_method_id);
        $this->assertEqualsWithDelta(12.5, (float) $row->total_charge, 0.001, 'The client total is ignored; the server quote is stored.');

        // Top-level camelCase methodId; another store's method is still rejected.
        $rejected = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'countryCode' => 'US', 'methodId' => self::OTHER_METHOD_ID,
        ]));
        $this->assertSame(422, $rejected->status());
        $this->assertSame(self::METHOD_ID, (int) DB::table('cart_shipping_rates')->value('shipping_method_id'));
    }

    private function assertOrderCalculateMatches(int $methodId): void
    {
        $calculated = app(OrderController::class)->calculate($this->request('POST', '/api/web/orders/order-calculate', [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'method_id' => $methodId,
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'],
        ]));
        $this->assertSame(200, $calculated->status(), $calculated->getContent());
        $data = $calculated->getData(true)['data'] ?? $calculated->getData(true);
        $this->assertSame($methodId, (int) $data['matchedRate']['methodId']);
        $this->assertEquals(12.5, $data['shippingCost']);
    }

    /**
     * The saved rate returns its total split into the shipping charge and
     * the zone handling fee of the server quote (shippingCharge +
     * handlingFee = total_charge), for every zone setting; the total is
     * unchanged and includes the fee once.
     */
    public function test_saved_rate_returns_the_handling_fee_split_of_its_quote(): void
    {
        Sanctum::actingAs($this->shopper);
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Another store's zone for the same country (a 50% fee) never applies.
        $otherZone = DB::table('shipping_zones')->insertGetId([
            'store_id' => 5, 'name' => 'Other US', 'zone_type' => 'country', 'countries' => json_encode(['US']), 'is_active' => true,
            'handling_fee_type' => 'single', 'handling_fee_amount' => 50, 'handling_fee_amount_type' => 'percentage',
            'show_handling_fee_separately' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $save = fn () => app(CartController::class)->saveShippingRate($this->request('POST', '/api/web/cart/add/shipping-by-rate', [
            'country' => 'US', 'state' => 'CA', 'city' => 'Bakersfield', 'zip' => '93313',
            'rate' => ['method_id' => self::METHOD_ID, 'service_type' => 'flat_rate', 'method_type' => 'flat_rate', 'total_charge' => 12.5],
        ]));
        $fetch = fn () => app(CartController::class)->getShippingRate($this->request('GET', '/api/web/cart/get/shipping-by-rate'))->getData(true)['data']['rate'];
        $split = fn (array $rate) => [(float) $rate['total_charge'], (float) $rate['shippingCharge'], (float) $rate['handlingFee'], $rate['showHandlingFeeSeparately']];

        // [zone type, zone amount, zone amount type, method amount, method amount type, shown] => [total, charge, fee, shown]
        $cases = [
            'no fee'                  => [['none', null, null, null, null, true], [12.5, 12.5, 0.0, false]],
            'zone 10% shown'          => [['single', 10, 'percentage', null, null, true], [13.75, 12.5, 1.25, true]],
            'zone fixed 2.00 shown'   => [['single', 2, 'fixed', null, null, true], [14.5, 12.5, 2.0, true]],
            'method 10% shown'        => [['per_method', null, null, 10, 'percentage', true], [13.75, 12.5, 1.25, true]],
            'method fixed 3.00 shown' => [['per_method', null, null, 3, 'fixed', true], [15.5, 12.5, 3.0, true]],
            'zone 7% combined'        => [['single', 7, 'percentage', null, null, false], [13.38, 12.5, 0.88, false]],
        ];
        foreach ($cases as $label => [[$type, $zoneAmount, $zoneAmountType, $methodAmount, $methodAmountType, $shown], $expected]) {
            DB::table('shipping_zones')->where('store_id', self::STORE_ID)->update(['handling_fee_type' => $type, 'handling_fee_amount' => $zoneAmount,
                'handling_fee_amount_type' => $zoneAmountType, 'show_handling_fee_separately' => $shown]);
            DB::table('shipping_methods')->where('id', self::METHOD_ID)->update(['handling_fee_amount' => $methodAmount, 'handling_fee_amount_type' => $methodAmountType]);

            $saved = $save();
            $this->assertContains($saved->status(), [200, 201], "{$label}: " . $saved->getContent());
            $this->assertSame($expected, $split($saved->getData(true)['data']['rate']), "{$label} (save response)");
            $rate = $fetch();
            $this->assertSame($expected, $split($rate), "{$label} (get)");
            $this->assertEqualsWithDelta($rate['total_charge'], $rate['shippingCharge'] + $rate['handlingFee'], 0.000001, "{$label}: the parts add up to the total");
        }

        // A rate saved before the fee was recorded: no fee invented.
        DB::table('cart_shipping_rates')->update(['handling_fee' => null, 'show_handling_fee_separately' => null]);
        $this->assertSame([13.38, 13.38, 0.0, false], $split($fetch()));

        // The store's precision: a 3-decimal currency shows 3 decimals and still reconciles.
        DB::table('currencies')->where('id', $this->currencyId)->update(['decimal_places' => 3]);
        DB::table('cart_shipping_rates')->update(['total_charge' => 13.375, 'handling_fee' => 0.875, 'show_handling_fee_separately' => true]);
        $this->app->forgetScopedInstances();
        $this->assertSame([13.375, 12.5, 0.875, true], $split($fetch()));
        $this->assertNotNull($otherZone);
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
