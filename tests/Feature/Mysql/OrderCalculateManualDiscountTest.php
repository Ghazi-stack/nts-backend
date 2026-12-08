<?php

namespace Tests\Feature\Mysql;

use App\Models\CentralUser;
use App\Models\FedexConfiguration;
use App\Models\User;
use App\Services\CurrencyConversionService;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * POST /api/web/orders/order-calculate on MySQL, through its real route and
 * middleware, with real Sanctum tokens:
 *  - storefront requests calculate as before and ignore a client
 *    manualDiscount (ECOMAPI-05);
 *  - dashboard staff (central token, store access, add_order) naming a draft
 *    with orderId get the manual discount saved on that draft, read from the
 *    tenant database;
 *  - only the selected shipping method (and FedEx service) is quoted, and
 *    FedEx services are requested concurrently.
 *
 * @group mysql
 */
class OrderCalculateManualDiscountTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;          // stores.legacy_store_id of central store 1
    private const OTHER_STORE_ID = 5;    // stores.legacy_store_id of central store 2
    private const STORE_HASH = 'store-abcdefghijkl';
    private const LAMP = 94612;   // price 75.61
    private const FLAT = 41;      // US: 12.50 per order
    private const FREE = 42;      // US: free from 80.00
    private const FEDEX = 45;     // US: FedEx real-time
    private const US = ['country_code' => 'US', 'state' => 'CA', 'city' => 'Karachi', 'postal_code' => '90001'];

    private int $usd;
    private int $eur;
    private int $jpy;
    private int $mug;   // price 20
    private int $draft; // store 4 draft: manual discount 10.00 USD
    private int $customerId;
    private CentralUser $staff;
    private ?string $failingService = null;   // FedEx service the fake rejects

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $central = DB::connection('central');
        $ownerId = $this->centralUser('Owner', 'owner@example.test', 1);
        $central->table('stores')->insert([
            ['id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
                'user_id' => $ownerId, 'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
                'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'store_hash' => 'store-otherotherot', 'legacy_store_id' => self::OTHER_STORE_ID, 'name' => 'Beta Store',
                'user_id' => $ownerId, 'base_url' => 'https://beta.example', 'tenant_database' => 'nts_test_tenant_beta',
                'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->staff = CentralUser::on('central')->findOrFail($this->staffMember('staff@example.test', 1, ['add_order']));

        $store = $central->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);
        $market = Mockery::mock(CurrencyConversionService::class);
        $market->shouldReceive('convert')->andThrow(new \RuntimeException('Market rates must not be used.'));
        $this->app->instance(CurrencyConversionService::class, $market);

        $this->usd = $this->currency('USD', 1, 2, true);
        $this->eur = $this->currency('EUR', 0.9, 2);
        $this->jpy = $this->currency('JPY', 150, 0);

        DB::table('products')->insert($this->product(self::LAMP, 'Imported lamp', 75.61));
        $this->mug = DB::table('products')->insertGetId($this->product(null, 'Mug', 20));

        $zone = DB::table('shipping_zones')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => json_encode(['US']), 'is_active' => true, 'handling_fee_type' => 'none',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipping_methods')->insert([
            $this->method(self::FLAT, $zone, 'flat_rate', 'Standard', ['flat_rate_amount' => 12.50, 'flat_rate_type' => 'per_order']),
            $this->method(self::FREE, $zone, 'free_shipping', 'Free', ['free_shipping_min_order' => 80]),
            $this->method(self::FEDEX, $zone, 'fedex_realtime', 'FedEx', []),
        ]);
        FedexConfiguration::unguarded(fn () => FedexConfiguration::create([
            'shipping_method_id' => self::FEDEX, 'client_id' => 'test', 'client_secret' => 'test',
            'account_number' => '123456789', 'api_base_url' => 'https://fedex.test', 'is_connected' => true,
            'enabled_services' => ['FEDEX_GROUND', 'FEDEX_2_DAY', 'STANDARD_OVERNIGHT'],
        ]));
        $this->fakeFedex();

        // The customer a dashboard draft was created for, and that draft.
        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->draft = $this->draftOrder(self::STORE_ID, 10.00);
    }

    // ------------------------------------------------------------ storefront

    /** Public storefront requests calculate normally, without any login. */
    public function test_a_public_storefront_request_calculates_normally(): void
    {
        $response = $this->calculate();

        $response->assertOk();
        $this->assertEquals(0.0, $response->json('data.manualDiscount'));
        $this->assertEquals(12.5, $response->json('data.shippingCost'));
        $this->assertSame(8811, $response->json('data.amount'));
        $this->assertNotNull($response->headers->get('Server-Timing'));
    }

    /** A shopper's manualDiscount is ignored, with or without a draft's orderId. */
    public function test_a_shopper_supplied_manual_discount_is_ignored(): void
    {
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10])->json('data.amount'));
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10, 'orderId' => (string) $this->draft])->json('data.amount'));

        // A signed-in shopper (tenant token) naming the dashboard draft gets no discount from it.
        $shopper = $this->shopperToken();
        $response = $this->calculate(['manualDiscount' => 10, 'orderId' => (string) $this->draft], $shopper);
        $response->assertOk();
        $this->assertEquals(0.0, $response->json('data.manualDiscount'));
        $this->assertSame(8811, $response->json('data.amount'));
    }

    // ------------------------------------------------------------ dashboard staff

    /** Staff with add_order get the discount saved on their store's draft. */
    public function test_authorized_staff_calculate_with_the_drafts_saved_discount(): void
    {
        $response = $this->calculate(['orderId' => (string) $this->draft], $this->staffToken());

        // 75.61 + 12.50 shipping - 10.00 saved on the draft
        $response->assertOk();
        $this->assertEquals(10.0, $response->json('data.manualDiscount'));
        $this->assertEquals(78.11, $response->json('data.amountDecimal'));
        $this->assertSame(7811, $response->json('data.amount'));
        // The calculation is recorded against the draft, as for its owner.
        $this->assertTrue($response->json('data.calculationRecorded'));
        $this->assertSame(1, DB::table('order_calculations')->where('order_id', $this->draft)->count());
    }

    /** The store owner (every permission) as well; leading zeros in orderId are accepted. */
    public function test_the_store_owner_can_calculate_a_draft(): void
    {
        $owner = CentralUser::on('central')->where('email', 'owner@example.test')->firstOrFail();
        $token = $owner->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;

        $this->assertSame(7811, $this->calculate(['orderId' => '000' . $this->draft], $token)->json('data.amount'));
    }

    /** The amount comes from the database: never from the payload. */
    public function test_the_discount_is_read_from_the_database_not_the_payload(): void
    {
        $token = $this->staffToken();

        $this->assertEquals(10.0, $this->calculate(['orderId' => (string) $this->draft, 'manualDiscount' => 999], $token)->json('data.manualDiscount'));

        DB::table('orders')->where('id', $this->draft)->update(['manual_discount' => 7.25]);
        $data = $this->calculate(['orderId' => (string) $this->draft, 'manualDiscount' => 0], $token)->json('data');
        $this->assertEquals(7.25, $data['manualDiscount']);
        $this->assertSame(8086, $data['amount']);

        DB::table('orders')->where('id', $this->draft)->update(['manual_discount' => 0]);
        $this->assertSame(8811, $this->calculate(['orderId' => (string) $this->draft, 'manualDiscount' => 10], $token)->json('data.amount'));
    }

    /** Saved in the draft's currency, converted to the charge currency as place-order does. */
    public function test_the_drafts_discount_is_converted_to_the_charge_currency(): void
    {
        DB::table('orders')->where('id', $this->draft)->update(['manual_discount' => 9, 'currency_code' => 'EUR', 'exchange_rate' => 0.9]);
        $token = $this->staffToken();

        // EUR draft, EUR charge: 68.05 + 11.25 - 9.00
        $eur = $this->calculate(['orderId' => (string) $this->draft, 'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9']], $token)->json('data');
        $this->assertEquals(9.0, $eur['manualDiscount']);
        $this->assertEquals(70.30, $eur['amountDecimal']);

        // USD charge: 9 EUR = 10.00 USD. JPY charge: 1500 yen.
        $this->assertEquals(10.0, $this->calculate(['orderId' => (string) $this->draft], $token)->json('data.manualDiscount'));
        $jpy = $this->calculate(['orderId' => (string) $this->draft, 'selectedCurrency' => ['id' => $this->jpy, 'exchangeRate' => '150']], $token)->json('data');
        $this->assertEquals(1500.0, $jpy['manualDiscount']);
        $this->assertSame(11342 + 1875 - 1500, $jpy['amount']);
    }

    /** Coupon and saved draft discount together, and the draft's customer is the coupon user. */
    public function test_the_drafts_discount_with_a_coupon(): void
    {
        $coupon = $this->coupon('SAVE5', 'per_total_discount', 5);

        $data = $this->calculate(['orderId' => (string) $this->draft, 'coupon' => $coupon], $this->staffToken())->json('data');

        // 75.61 + 12.50 - coupon 5 - manual 10
        $this->assertEquals(5.0, $data['convertedCouponDiscount']);
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertEquals(73.11, $data['amountDecimal']);
    }

    /** Multi-address and several products: the discount applies once. */
    public function test_multi_address_with_coupon_and_the_drafts_discount(): void
    {
        $data = $this->calculate([
            'isMultiAddress' => true,
            'orderId' => (string) $this->draft,
            'coupon' => $this->coupon('SAVE5', 'per_total_discount', 5),
            'destinations' => [
                ['methodId' => self::FLAT, 'serviceType' => 'flat_rate', 'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90001'],
                    'products' => [['product_id' => self::LAMP, 'quantity' => 1]]],
                ['methodId' => self::FLAT, 'serviceType' => 'flat_rate', 'destination' => ['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'],
                    'products' => [['product_id' => $this->mug, 'quantity' => 2]]],
            ],
        ], $this->staffToken())->json('data');

        // 75.61 + 40 + 2 x 12.50 - 5 - 10
        $this->assertEquals(25.0, $data['shippingCost']);
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertEquals(125.61, $data['amountDecimal']);
        $this->assertCount(2, $data['matchedRate']);
    }

    /** Staff of the store without add_order cannot apply the discount. */
    public function test_staff_without_add_order_cannot_apply_the_discount(): void
    {
        $viewer = CentralUser::on('central')->findOrFail($this->staffMember('viewer@example.test', 1, ['view_orders']));
        $token = $viewer->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;

        $response = $this->calculate(['orderId' => (string) $this->draft], $token);

        $response->assertStatus(403);
        $this->assertSame(0, DB::table('order_calculations')->count());
    }

    /** Missing, invalid, expired or customer tokens never reach the staff discount. */
    public function test_invalid_or_missing_staff_tokens_get_no_discount(): void
    {
        $expired = $this->staff->createToken('auth_token', ['*'], now()->subMinute())->plainTextToken;
        [$id] = explode('|', $this->staffToken(), 2);
        $customerAccount = CentralUser::on('central')->findOrFail($this->staffMember('customer@example.test', 1, ['add_order'], userRole: 2));

        foreach ([
            null,                                                    // no token
            'not-a-token',                                           // garbage
            $id . '|' . str_repeat('x', 40),                         // a real token id, wrong secret
            $expired,                                                // expired
            $customerAccount->createToken('auth_token', ['*'], now()->addDay())->plainTextToken, // customer role
        ] as $token) {
            $response = $this->calculate(['orderId' => (string) $this->draft, 'manualDiscount' => 10], $token);
            $response->assertOk();
            $this->assertEquals(0.0, $response->json('data.manualDiscount'));
            $this->assertSame(8811, $response->json('data.amount'));
        }
        $this->assertSame(0, DB::table('order_calculations')->count());
    }

    /** Staff cannot read another store's draft, nor use another store's access. */
    public function test_staff_cannot_use_another_stores_draft(): void
    {
        // Another store's draft in the same tenant database: not this store's (legacy_store_id 4).
        $otherDraft = $this->draftOrder(self::OTHER_STORE_ID, 30.00);
        $this->calculate(['orderId' => (string) $otherDraft], $this->staffToken())
            ->assertStatus(404)->assertJsonPath('message', 'Draft order not found.');

        // A placed order is not a draft.
        DB::table('orders')->where('id', $this->draft)->update(['is_draft' => 0, 'order_number' => '1001']);
        $this->calculate(['orderId' => (string) $this->draft], $this->staffToken())->assertStatus(404);
        DB::table('orders')->where('id', $this->draft)->update(['is_draft' => 1, 'order_number' => null]);

        // Staff of store 2 only (add_order there) calling with store 1's hash.
        $outsider = CentralUser::on('central')->findOrFail($this->staffMember('outsider@example.test', 2, ['add_order']));
        $token = $outsider->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;
        $this->calculate(['orderId' => (string) $this->draft], $token)->assertStatus(403);

        $this->assertSame(0, DB::table('order_calculations')->count());
    }

    // ------------------------------------------------------------ shipping

    /** Store shipping settings are read per quote: a changed rate applies to the next request. */
    public function test_a_changed_shipping_rate_applies_to_the_next_calculation(): void
    {
        $this->assertEquals(12.5, $this->calculate()->json('data.shippingCost'));

        DB::table('shipping_methods')->where('id', self::FLAT)->update(['flat_rate_amount' => 9.75]);
        $this->assertEquals(9.75, $this->calculate()->json('data.shippingCost'));

        DB::table('shipping_methods')->where('id', self::FLAT)->update(['is_active' => false]);
        $this->calculate()->assertStatus(422);
    }

    /** A flat-rate selection never calls FedEx, even with FedEx methods in the zone. */
    public function test_a_static_method_never_calls_the_carrier(): void
    {
        $this->calculate()->assertOk();
        $this->calculate(['orderId' => (string) $this->draft], $this->staffToken())->assertOk();

        Http::assertNothingSent();
    }

    /** The selected FedEx service only: one rate request, not one per enabled service. */
    public function test_a_fedex_selection_requests_only_its_service(): void
    {
        $data = $this->calculate(['method_id' => self::FEDEX, 'service_type' => 'FEDEX_2_DAY', 'orderId' => (string) $this->draft], $this->staffToken())->json('data');

        // 75.61 + 22.00 (2 day) - 10
        $this->assertEquals(22.0, $data['shippingCost']);
        $this->assertEquals(87.61, $data['amountDecimal']);
        $rateRequests = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/rate/'));
        $this->assertCount(1, $rateRequests);
        $this->assertSame('FEDEX_2_DAY', $rateRequests->first()[0]['requestedShipment']['serviceType']);
    }

    /** Every enabled service is still quoted where all rates are listed (get-shipping-rates). */
    public function test_all_enabled_fedex_services_are_still_quoted_for_rate_lists(): void
    {
        $rates = app(\App\Services\FedEx\ShippingRateService::class)->getCheckoutShippingRates(
            self::US,
            app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(self::STORE_ID, [['product_id' => self::LAMP, 'quantity' => 1]]),
            self::STORE_ID,
            null,
            'USD'
        )['rates'];

        $fedex = collect($rates)->where('method_id', self::FEDEX)->pluck('total_charge', 'service_type')->all();
        $this->assertEquals(['FEDEX_GROUND' => 15.0, 'FEDEX_2_DAY' => 22.0, 'STANDARD_OVERNIGHT' => 40.0], $fedex);
        $this->assertCount(3, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/rate/')));
    }

    /** One failing FedEx service never hides the others. */
    public function test_one_failing_fedex_service_keeps_the_others(): void
    {
        $this->failingService = 'FEDEX_GROUND';

        $rates = app(\App\Services\FedEx\FedExRateService::class)->getRates(
            FedexConfiguration::firstOrFail(),
            ['origin_postal_code' => '33139', 'origin_country_code' => 'US', 'destination_postal_code' => '90001',
                'destination_country_code' => 'US', 'total_weight' => 1, 'weight_unit' => 'LB'],
            'USD'
        );

        $this->assertTrue($rates['success']);
        $this->assertEqualsCanonicalizing(['FEDEX_2_DAY', 'STANDARD_OVERNIGHT'], array_column($rates['rates'], 'service_type'));
    }

    // ------------------------------------------------------------ helpers

    /** POST order-calculate; $token is sent as a Bearer token (central or tenant). */
    private function calculate(array $extra = [], ?string $token = null)
    {
        // Each call authenticates afresh, as separate HTTP requests do.
        $this->app['auth']->forgetGuards();
        $headers = ['X-Store-Hash' => self::STORE_HASH];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $this->postJson('/api/web/orders/order-calculate', $this->payload($extra), $headers);
    }

    private function payload(array $extra = []): array
    {
        $payload = $extra + [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => '1.000000'],
            'coupon' => null,
        ];
        if (!$payload['isMultiAddress']) {
            $payload += [
                'method_id' => self::FLAT,
                'service_type' => 'flat_rate',
                'destination' => self::US,
                'products' => [['product_id' => self::LAMP, 'quantity' => 1]],
            ];
        }

        return $payload;
    }

    private function staffToken(): string
    {
        return $this->staff->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;
    }

    /** A storefront shopper's (tenant) login token: the draft's customer. */
    private function shopperToken(): string
    {
        $userId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::on('tenant')->findOrFail($userId)->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;
    }

    private function centralUser(string $name, string $email, int $role): int
    {
        return DB::connection('central')->table('users')->insertGetId([
            'name' => $name, 'email' => $email, 'password' => bcrypt('secret123'), 'userRole' => $role,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A dashboard user who is a member of central store $centralStoreId with $permissions there. */
    private function staffMember(string $email, int $centralStoreId, array $permissions, int $userRole = 3): int
    {
        $central = DB::connection('central');
        $userId = $this->centralUser('Staff', $email, $userRole);
        $central->table('store_user')->insert(['store_id' => $centralStoreId, 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($permissions as $name) {
            $permissionId = $central->table('permissions')->where('name', $name)->value('id')
                ?? $central->table('permissions')->insertGetId([
                    'name' => $name, 'label' => $name, 'group' => 'orders', 'slug' => 'orders.' . $name,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            $central->table('user_permissions')->insert([
                'user_id' => $userId, 'permission_id' => $permissionId, 'store_id' => $centralStoreId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $userId;
    }

    /** A draft as the dashboard saves it: manual discount in the draft's currency. */
    private function draftOrder(int $storeId, float $manualDiscount): int
    {
        return DB::table('orders')->insertGetId([
            'store_id' => $storeId, 'order_number' => null, 'is_draft' => 1, 'status' => 'Draft',
            'customer_id' => $this->customerId, 'total_amount' => 0, 'shipping_cost' => 0,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'manual_discount' => $manualDiscount, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function coupon(string $code, string $type, float $amount): array
    {
        $id = DB::table('coupon_code')->insertGetId([
            'store_id' => self::STORE_ID, 'couponCode' => $code, 'discountType' => $type,
            'discountAmount' => $amount, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'couponCode' => $code];
    }

    /** FedEx sandbox stand-in: OAuth token and one rate per requested service. */
    private function fakeFedex(): void
    {
        $charges = ['FEDEX_GROUND' => 15.0, 'FEDEX_2_DAY' => 22.0, 'STANDARD_OVERNIGHT' => 40.0];
        Http::fake([
            'fedex.test/oauth/token' => Http::response(['access_token' => 'token', 'expires_in' => 3600]),
            'fedex.test/rate/*' => function (HttpRequest $request) use ($charges) {
                $service = $request['requestedShipment']['serviceType'] ?? '';
                if ($service === $this->failingService) {
                    return Http::response(['errors' => [['code' => 'SERVICE.UNAVAILABLE', 'message' => 'Unavailable']]], 400);
                }

                return Http::response(['output' => ['rateReplyDetails' => [[
                    'serviceType' => $service,
                    'serviceName' => $service,
                    'ratedShipmentDetails' => [['rateType' => 'ACCOUNT', 'currency' => 'USD', 'totalNetCharge' => $charges[$service] ?? 0]],
                ]]]]);
            },
        ]);
    }

    private function currency(string $code, float $rate, int $decimals, bool $default = false): int
    {
        return DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $code, 'exchange_rate' => $rate,
            'decimal_places' => $decimals, 'enabled' => true, 'is_default' => $default, 'is_transactional' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function product(?int $id, string $name, float $price): array
    {
        return array_filter(['id' => $id], fn ($v) => $v !== null) + [
            'store_id' => self::STORE_ID, 'name' => $name, 'sku' => strtoupper(substr(md5($name), 0, 8)),
            'msrp' => $price + 20, 'price' => $price, 'cost_price' => 1, 'sale_price' => 0,
            'weight' => 1, 'current_stock' => 50, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function method(int $id, int $zoneId, string $type, string $name, array $fields): array
    {
        return array_merge([
            'id' => $id, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => $type,
            'display_name' => $name, 'is_active' => true, 'flat_rate_amount' => null, 'flat_rate_type' => null,
            'free_shipping_min_order' => null, 'use_discounted_subtotal' => false,
            'created_at' => now(), 'updated_at' => now(),
        ], $fields);
    }
}
