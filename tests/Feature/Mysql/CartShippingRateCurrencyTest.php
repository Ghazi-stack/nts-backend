<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\FedEx\CheckoutShippingController;
use App\Http\Controllers\api\Web\CartController;
use App\Http\Controllers\api\Web\OrderController;
use App\Models\FedexConfiguration;
use App\Models\User;
use App\Services\CartContextService;
use App\Services\FedEx\FedExRateService;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * POST web/cart/add/shipping-by-rate saves the selected rate in the currency
 * the checkout rates were requested and shown in:
 *  - total_charge / currency:      amount and code the shopper saw;
 *  - chargeTotal / chargeCurrency: the quoted amount and the currency it is
 *    charged in (store default for a display-only currency).
 * The amount is always re-quoted by the server (never the submitted one),
 * and is never converted twice by the draft order or order-calculate.
 *
 * FedEx is mocked (no network); currencies use the store's saved rates.
 *
 * @group mysql
 */
class CartShippingRateCurrencyTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const FLAT_ID = 41;     // flat 12.50 per order
    private const FEDEX_ID = 13;    // FedEx real-time
    private const OTHER_METHOD_ID = 99;
    private const PKR_RATE = 276.9316;   // 19.14 x rate = 5300.47 (as reported)

    private int $usdId;
    private int $pkrId;
    private int $eurId;
    private int $productId;
    private int $customerId;
    private User $shopper;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();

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

        $currency = fn (int $storeId, string $code, float $rate, bool $default, bool $transactional) => DB::table('currencies')->insertGetId([
            'store_id' => $storeId, 'code' => $code, 'name' => $code, 'symbol' => $code, 'exchange_rate' => $rate,
            'decimal_places' => 2, 'enabled' => true, 'is_default' => $default, 'is_transactional' => $transactional,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->usdId = $currency(self::STORE_ID, 'USD', 1, true, true);
        $this->pkrId = $currency(self::STORE_ID, 'PKR', self::PKR_RATE, false, false);   // display-only
        $this->eurId = $currency(self::STORE_ID, 'EUR', 0.9, false, true);               // transactional
        // Another store's PKR with a different rate must never apply.
        $currency(5, 'USD', 1, true, true);
        $currency(5, 'PKR', 1000, false, false);

        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'weight' => 2, 'current_stock' => 10,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $zoneId = DB::table('shipping_zones')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => json_encode(['US']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipping_methods')->insert([
            ['id' => self::FLAT_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate',
                'display_name' => 'Flat rates', 'is_active' => true, 'flat_rate_amount' => 12.50, 'flat_rate_type' => 'per_order',
                'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::FEDEX_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'fedex_realtime',
                'display_name' => 'FedEx services', 'is_active' => true, 'flat_rate_amount' => null, 'flat_rate_type' => null,
                'sort_order' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::OTHER_METHOD_ID, 'shipping_zone_id' => $zoneId, 'store_id' => 5, 'method_type' => 'flat_rate',
                'display_name' => 'Other store', 'is_active' => true, 'flat_rate_amount' => 1, 'flat_rate_type' => 'per_order',
                'sort_order' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create([
            'shipping_method_id' => self::FEDEX_ID, 'client_id' => 'test', 'client_secret' => 'test',
            'account_number' => 'test', 'is_connected' => true,
        ]));

        // FedEx quotes in the requested currency: 19.14 USD, 17.50 EUR.
        $fedex = Mockery::mock(FedExRateService::class);
        $fedex->shouldReceive('getRates')->andReturnUsing(fn ($config, array $shipment, $currency) => [
            'success' => true,
            'rates' => [[
                'service_type' => 'FEDEX_GROUND', 'display_name' => 'FedEx Ground',
                'total_charge' => $currency === 'EUR' ? 17.50 : 19.14, 'currency' => $currency,
            ]],
        ]);
        $this->app->instance(FedExRateService::class, $fedex);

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

    public function test_pkr_rate_is_saved_and_returned_in_pkr_with_its_usd_charge(): void
    {
        $this->cart();
        $rates = $this->rates('PKR');
        $ground = $this->rateFor($rates, self::FEDEX_ID);
        $this->assertSame('PKR', $ground['currency']);
        $this->assertEquals(19.14, $ground['chargeTotal']);
        $this->assertSame('USD', $ground['chargeCurrency']);
        $this->assertEqualsWithDelta(5300.47, $ground['total_charge'], 0.001); // 19.14 x 276.9316 = 5300.4708

        // The payload from the report: rate currency inside rate, amount as a string.
        $saved = $this->save([
            'country' => 'US', 'city' => '', 'state' => 'CA', 'zip' => '93313', 'cartId' => [643],
            'rate' => ['method_id' => self::FEDEX_ID, 'service_type' => 'FEDEX_GROUND', 'method_type' => 'fedex_realtime',
                'total_charge' => '5300.47', 'currency' => 'PKR'],
        ]);
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $rate = $saved->getData(true)['data']['rate'];
        $this->assertEqualsWithDelta(5300.47, $rate['total_charge'], 0.001);
        $this->assertSame('PKR', $rate['currency']);
        $this->assertEqualsWithDelta(19.14, $rate['chargeTotal'], 0.0001);
        $this->assertSame('USD', $rate['chargeCurrency']);

        $row = DB::table('cart_shipping_rates')->first();
        $this->assertEqualsWithDelta(5300.47, (float) $row->total_charge, 0.001);
        $this->assertSame('PKR', $row->currency);
        $this->assertEqualsWithDelta(19.14, (float) $row->charge_total, 0.0001);
        $this->assertSame('USD', $row->charge_currency);

        // GET returns exactly what the save returned.
        $fetched = app(CartController::class)->getShippingRate($this->request('GET', '/x'))->getData(true)['data'];
        $this->assertSame($rate, $fetched['rate']);

        // Order-calculate charges the USD amount once (display-only currency
        // is charged in the default): no second conversion of the PKR total.
        $calculated = $this->calculate(self::FEDEX_ID, $this->pkrId, 'FEDEX_GROUND');
        $this->assertEqualsWithDelta(19.14, $calculated['shippingCost'], 0.001);
    }

    public function test_usd_rate_is_saved_in_usd(): void
    {
        $this->cart();
        $this->assertEquals(12.5, $this->rateFor($this->rates('USD'), self::FLAT_ID)['total_charge']);

        $saved = $this->save(['countryCode' => 'US', 'state' => 'CA', 'zip' => '93313', 'currency' => 'USD',
            'rate' => ['method_id' => self::FLAT_ID, 'service_type' => 'flat_rate', 'method_type' => 'flat_rate', 'total_charge' => 12.5]]);
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $rate = $saved->getData(true)['data']['rate'];
        $this->assertEquals(12.5, $rate['total_charge']);
        $this->assertSame('USD', $rate['currency']);
        $this->assertEquals(12.5, $rate['chargeTotal']);
        $this->assertSame('USD', $rate['chargeCurrency']);
        $this->assertEqualsWithDelta(12.5, $this->calculate(self::FLAT_ID, $this->usdId)['shippingCost'], 0.001);
    }

    public function test_transactional_eur_rate_is_saved_in_eur_for_static_and_fedex_methods(): void
    {
        $this->cart();
        $rates = $this->rates('EUR');
        $this->assertEquals(11.25, $this->rateFor($rates, self::FLAT_ID)['total_charge']);   // 12.50 x 0.9
        $this->assertEquals(17.5, $this->rateFor($rates, self::FEDEX_ID)['total_charge']);

        foreach ([[self::FLAT_ID, 'flat_rate', 11.25], [self::FEDEX_ID, 'FEDEX_GROUND', 17.5]] as [$methodId, $service, $expected]) {
            $saved = $this->save(['countryCode' => 'US', 'state' => 'CA', 'zip' => '93313',
                'rate' => ['methodId' => $methodId, 'serviceType' => $service, 'totalCharge' => 0.01, 'currency' => 'EUR']]);
            $this->assertSame(201, $saved->status(), $saved->getContent());
            $rate = $saved->getData(true)['data']['rate'];
            $this->assertEquals($expected, $rate['total_charge'], $service);
            $this->assertSame('EUR', $rate['currency']);
            // Transactional: charged in EUR, the same amount.
            $this->assertEquals($expected, $rate['chargeTotal']);
            $this->assertSame('EUR', $rate['chargeCurrency']);
        }
        $this->assertSame(1, DB::table('cart_shipping_rates')->count(), 'A new selection replaces the previous rate.');
    }

    public function test_without_a_currency_the_store_default_is_used(): void
    {
        $this->cart();
        $saved = $this->save(['countryCode' => 'US', 'state' => 'CA', 'zip' => '93313', 'rate' => ['method_id' => self::FLAT_ID]]);
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $rate = $saved->getData(true)['data']['rate'];
        $this->assertEquals(12.5, $rate['total_charge']);
        $this->assertSame('USD', $rate['currency']);
    }

    public function test_draft_order_receives_the_default_currency_amount_not_the_display_amount(): void
    {
        $adminId = DB::connection('central')->table('users')->insertGetId([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => bcrypt('secret123'), 'userRole' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::on('central')->findOrFail($adminId), 'sanctum');
        $created = app(OrderController::class)->storeFromDashboard($this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->customerId,
            'isDraft' => true,
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'method_id' => self::FLAT_ID,
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'],
            'shippingMethod' => ['service_type' => 'flat_rate', 'method_type' => 'flat_rate', 'cost' => 12.5],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Test Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            ],
        ]));
        $this->assertSame(200, $created->status(), $created->getContent());
        $token = DB::table('cart_shipping_rates')->value('quote_token');
        app(CartContextService::class)->setCurrentDraft(self::STORE_ID, $this->shopper, null, $token);
        Sanctum::actingAs($this->shopper);

        $saved = $this->save(['countryCode' => 'US', 'state' => 'CA', 'zip' => '93313',
            'rate' => ['method_id' => self::FEDEX_ID, 'service_type' => 'FEDEX_GROUND', 'currency' => 'PKR']]);
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $this->assertEqualsWithDelta(5300.47, $saved->getData(true)['data']['rate']['total_charge'], 0.001);

        // The draft (totalled in USD product prices) gets 19.14, not 5300.47.
        $order = DB::table('orders')->where('is_draft', 1)->latest('id')->first();
        $this->assertEqualsWithDelta(19.14, (float) $order->shipping_cost, 0.001);
        $this->assertEqualsWithDelta(25 + 19.14, (float) $order->total_amount, 0.001);
    }

    public function test_invalid_stale_and_foreign_rates_are_rejected_and_nothing_is_saved(): void
    {
        $this->cart();
        $cases = [
            'another store\'s method' => ['rate' => ['method_id' => self::OTHER_METHOD_ID, 'currency' => 'PKR']],
            'unknown method' => ['rate' => ['method_id' => 123456, 'currency' => 'PKR']],
            'service not offered (stale)' => ['rate' => ['method_id' => self::FEDEX_ID, 'service_type' => 'FEDEX_2_DAY', 'currency' => 'PKR']],
            'currency mismatch' => ['currency' => 'USD', 'rate' => ['method_id' => self::FLAT_ID, 'currency' => 'PKR']],
            'malformed currency' => ['rate' => ['method_id' => self::FLAT_ID, 'currency' => 'RUPEES']],
        ];
        foreach ($cases as $label => $payload) {
            $response = $this->save(['countryCode' => 'US', 'state' => 'CA', 'zip' => '93313'] + $payload);
            $this->assertSame(422, $response->status(), $label . ': ' . $response->getContent());
        }
        $this->assertSame(0, DB::table('cart_shipping_rates')->count());

        // Destination outside every zone: no rate for it, nothing saved.
        $response = $this->save(['countryCode' => 'FR', 'zip' => '75001', 'rate' => ['method_id' => self::FLAT_ID, 'currency' => 'PKR']]);
        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertSame(0, DB::table('cart_shipping_rates')->count());
    }

    public function test_only_this_stores_exchange_rate_is_used(): void
    {
        $this->cart();
        $saved = $this->save(['countryCode' => 'US', 'state' => 'CA', 'zip' => '93313',
            'rate' => ['method_id' => self::FLAT_ID, 'currency' => 'PKR']]);
        $this->assertSame(201, $saved->status(), $saved->getContent());
        // 12.50 x 276.9316 = 3461.645 (store 4), never 12.50 x 1000 (store 5).
        $this->assertEqualsWithDelta(3461.645, $saved->getData(true)['data']['rate']['total_charge'], 0.0051, 'Half-cent rounding either way.');
    }

    // ------------------------------------------------------------ helpers

    private function cart(): void
    {
        Sanctum::actingAs($this->shopper);
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function rates(string $currency): array
    {
        $response = app(CheckoutShippingController::class)->getRates($this->request('POST', '/api/web/checkout/get-shipping-rates', [
            'destination' => ['state' => 'CA', 'country_code' => 'US', 'postal_code' => '93313'],
            'currency' => $currency,
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->getData(true)['data']['rates']['rates'];
    }

    private function rateFor(array $rates, int $methodId): array
    {
        foreach ($rates as $rate) {
            if ((int) $rate['method_id'] === $methodId) {
                return $rate;
            }
        }
        $this->fail("No rate for method {$methodId}.");
    }

    private function save(array $payload)
    {
        return app(CartController::class)->saveShippingRate($this->request('POST', '/api/web/cart/add/shipping-by-rate', $payload));
    }

    private function calculate(int $methodId, int $currencyId, ?string $serviceType = null): array
    {
        $response = app(OrderController::class)->calculate($this->request('POST', '/api/web/orders/order-calculate', [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $currencyId, 'exchangeRate' => (float) DB::table('currencies')->where('id', $currencyId)->value('exchange_rate')],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'method_id' => $methodId,
            'service_type' => $serviceType,
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->getData(true)['data'] ?? $response->getData(true);
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
