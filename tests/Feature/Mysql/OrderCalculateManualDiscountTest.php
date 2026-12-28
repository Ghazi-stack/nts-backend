<?php

namespace Tests\Feature\Mysql;

use App\Models\CentralUser;
use App\Models\FedexConfiguration;
use App\Models\User;
use App\Services\CurrencyConversionService;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * POST /api/web/orders/order-calculate (storefront) and
 * POST /api/dashboard/orders/order-calculate (dashboard) on MySQL, through
 * their real routes and middleware, with real Sanctum tokens:
 *  - storefront requests calculate as before and ignore a client
 *    manualDiscount (ECOMAPI-05) and "type": "dashboard";
 *  - dashboard requests need a valid dashboard (central) login with
 *    store access and add_order, on every request;
 *  - a manual discount session (manualDiscount starts it, sessionToken
 *    recalculates with it, both update it) keeps one draft workflow's
 *    discount server-side; several sessions of one
 *    staff member stay apart; creating the draft (existing / new customer)
 *    transfers the discount and clears only that session;
 *  - an existing draft keeps its saved discount (orderId for staff, the
 *    existing draft link for the customer), with no session;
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
    private string $fedexCurrency = 'USD';     // currency of the fake FedEx rates
    private bool $fedexDown = false;           // every FedEx rate request answers 503
    private ?array $fedexAccountCurrencies = null; // currencies the FedEx account accepts (null: any)
    private ?User $shopper = null;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
        ]);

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
        $this->assertArrayNotHasKey('sessionToken', $response->json('data'));
        $this->assertArrayNotHasKey('session_token', $response->json('data'));
        $this->assertNotNull($response->headers->get('Server-Timing'));
    }

    /** A shopper's manualDiscount, orderId, action or sessionToken changes nothing. */
    public function test_a_shopper_supplied_manual_discount_is_ignored(): void
    {
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10])->json('data.amount'));
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10, 'orderId' => (string) $this->draft])->json('data.amount'));
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10, 'sessionToken' => str_repeat('a', 64)])->json('data.amount'));

        // A signed-in shopper (tenant token) naming the dashboard draft gets no discount from it.
        $response = $this->calculate(['manualDiscount' => 10, 'orderId' => (string) $this->draft], $this->shopperToken());
        $response->assertOk();
        $this->assertEquals(0.0, $response->json('data.manualDiscount'));
        $this->assertSame(8811, $response->json('data.amount'));
        $this->assertSame(0, DB::table('pending_manual_discounts')->count());
    }

    // ------------------------------------------------------------ dashboard authentication

    /** type "dashboard" never works without a valid dashboard login. */
    public function test_type_dashboard_without_valid_staff_authentication_is_rejected(): void
    {
        $expired = $this->staff->createToken('auth_token', ['*'], now()->subMinute())->plainTextToken;
        $revoked = $this->staffToken();
        $this->staff->tokens()->where('id', (int) explode('|', $revoked, 2)[0])->delete();
        [$id] = explode('|', $this->staffToken(), 2);
        $customerAccount = CentralUser::on('central')->findOrFail($this->staffMember('customer@example.test', 1, ['add_order'], userRole: 2));

        foreach ([
            'no token' => null,
            'garbage' => 'not-a-token',
            'wrong secret' => $id . '|' . str_repeat('x', 40),
            'expired' => $expired,
            'revoked' => $revoked,
            'shopper' => $this->shopperToken(),
            'customer account' => $customerAccount->createToken('auth_token', ['*'], now()->addDay())->plainTextToken,
        ] as $case => $token) {
            $response = $this->dashboardCalculate(['manualDiscount' => 10], $token);
            // Rejected by the route middleware or by the staff check.
            $this->assertContains($response->status(), [401, 403], $case . ': ' . $response->getContent());
        }
        $this->assertSame(0, DB::table('pending_manual_discounts')->count());
    }

    /** The storefront endpoint has no dashboard mode: "type": "dashboard" changes nothing there. */
    public function test_the_storefront_endpoint_ignores_type_dashboard(): void
    {
        foreach ([null, $this->staffToken()] as $token) {
            $response = $this->calculate(['type' => 'dashboard', 'manualDiscount' => 10], $token);
            $response->assertOk();
            $this->assertSame(8811, $response->json('data.amount'));
            $this->assertEquals(0.0, $response->json('data.manualDiscount'));
            $this->assertArrayNotHasKey('sessionToken', $response->json('data'));
        }
        $this->assertSame(0, DB::table('pending_manual_discounts')->count());
    }

    /** Staff need add_order and access to this store; the owner has every permission. */
    public function test_dashboard_requests_need_add_order_and_store_access(): void
    {
        $viewer = CentralUser::on('central')->findOrFail($this->staffMember('viewer@example.test', 1, ['view_orders']));
        $this->dashboardCalculate(['manualDiscount' => 10], $this->tokenFor($viewer))->assertStatus(403);

        // Staff of store 2 only (add_order there) calling with store 1's hash.
        $outsider = CentralUser::on('central')->findOrFail($this->staffMember('outsider@example.test', 2, ['add_order']));
        $this->dashboardCalculate(['manualDiscount' => 10], $this->tokenFor($outsider))->assertStatus(403);
        $this->assertSame(0, DB::table('pending_manual_discounts')->count());

        $owner = CentralUser::on('central')->where('email', 'owner@example.test')->firstOrFail();
        $this->dashboardCalculate(['manualDiscount' => 10], $this->tokenFor($owner))->assertOk();
    }

    // ------------------------------------------------------------ sessions

    /** manualDiscount alone starts a session: saved server-side, a server-generated token returned once. */
    public function test_a_manual_discount_alone_starts_a_session_with_a_server_token(): void
    {
        // A token the browser makes up is never accepted as a new session.
        $this->dashboardCalculate(['manualDiscount' => 10, 'sessionToken' => 'chosen-by-the-browser'], $this->staffToken())->assertStatus(404);
        $this->assertSame(0, DB::table('pending_manual_discounts')->count());

        $response = $this->dashboardCalculate(['manualDiscount' => 10], $this->staffToken());

        // 75.61 + 12.50 - 10
        $response->assertOk();
        $data = $response->json('data');
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertSame(7811, $data['amount']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $data['sessionToken']);
        $this->assertArrayNotHasKey('session_token', $data, 'Only the camelCase key is returned.');
        $this->assertNotNull($data['sessionExpiresAt']);

        $row = DB::table('pending_manual_discounts')->sole();
        $this->assertSame(hash('sha256', $data['sessionToken']), $row->token_hash, 'Only the token hash is stored.');
        $this->assertSame(self::STORE_ID, (int) $row->store_id);
        $this->assertSame((int) $this->staff->id, (int) $row->staff_user_id);
        $this->assertEquals(10.0, (float) $row->discount_amount);
        $this->assertSame('USD', $row->currency_code);
        $this->assertTrue(now()->lt($row->expires_at));
    }

    /** Ordinary recalculation (sessionToken only) uses the saved discount with the latest inputs. */
    public function test_recalculation_uses_the_saved_discount_with_the_latest_inputs(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);

        $data = $this->dashboardCalculate(['sessionToken' => $session], $token)->json('data');
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertSame(7811, $data['amount']);
        $this->assertArrayNotHasKey('sessionToken', $data, 'No new session on recalculation.');
        $this->assertArrayNotHasKey('session_token', $data);

        // Updated products, quantities, coupon and currency: the saved discount follows them.
        // EUR: 2 x 68.05 + 3 x 18.00 + 11.25 shipping - coupon 5.00 (a EUR coupon) - manual 9.00 (10 USD)
        $data = $this->dashboardCalculate([
            'sessionToken' => $session,
            'products' => [['product_id' => self::LAMP, 'quantity' => 2], ['product_id' => $this->mug, 'quantity' => 3]],
            'coupon' => $this->coupon('SAVE5', 'per_total_discount', 5, 'EUR'),
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9'],
        ], $token)->json('data');
        $this->assertEquals(9.0, $data['manualDiscount']);
        $this->assertEquals(5.0, $data['convertedCouponDiscount']);
        $this->assertEquals(187.35, $data['amountDecimal']);

        // Multi-address: applied once. 75.61 + 40 + 2 x 12.50 - 10
        $data = $this->dashboardCalculate([
            'sessionToken' => $session,
            'isMultiAddress' => true,
            'destinations' => [
                ['methodId' => self::FLAT, 'serviceType' => 'flat_rate', 'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '90001'],
                    'products' => [['product_id' => self::LAMP, 'quantity' => 1]]],
                ['methodId' => self::FLAT, 'serviceType' => 'flat_rate', 'destination' => ['countryCode' => 'US', 'state' => 'NY', 'postalCode' => '10001'],
                    'products' => [['product_id' => $this->mug, 'quantity' => 2]]],
            ],
        ], $token)->json('data');
        $this->assertEquals(130.61, $data['amountDecimal']);

        // The saved amount never changed.
        $this->assertEquals(10.0, (float) DB::table('pending_manual_discounts')->value('discount_amount'));
    }

    /** sessionToken + manualDiscount replaces the saved amount; sessionToken alone never does. */
    public function test_a_session_token_with_a_manual_discount_updates_the_saved_amount(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);

        $data = $this->dashboardCalculate(['sessionToken' => $session, 'manualDiscount' => 7.25], $token)->json('data');
        $this->assertEquals(7.25, $data['manualDiscount']);
        $this->assertSame(8086, $data['amount']);

        $this->assertSame(8086, $this->dashboardCalculate(['sessionToken' => $session], $token)->json('data.amount'));
        $this->assertEquals(7.25, (float) DB::table('pending_manual_discounts')->value('discount_amount'));

        // In another currency: saved in that currency.
        $this->dashboardCalculate(['sessionToken' => $session, 'manualDiscount' => 9,
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9']], $token)->assertOk();
        $row = DB::table('pending_manual_discounts')->sole();
        $this->assertSame('EUR', $row->currency_code);
        $this->assertEquals(10.0, $this->dashboardCalculate(['sessionToken' => $session], $token)->json('data.manualDiscount'));

        // A failed calculation never saves the new amount.
        $this->dashboardCalculate(['sessionToken' => $session, 'manualDiscount' => 1, 'method_id' => 999], $token)->assertStatus(422);
        $this->assertEquals(9.0, (float) DB::table('pending_manual_discounts')->value('discount_amount'));
    }

    /** One staff member, several draft workflows at once: each session keeps its own discount. */
    public function test_simultaneous_sessions_of_one_staff_member_stay_isolated(): void
    {
        $token = $this->staffToken();
        $first = $this->startDiscountSession(10, $token);
        $second = $this->startDiscountSession(3, $token);
        $third = $this->startDiscountSession(0, $token);

        $this->assertNotSame($first, $second);
        $this->assertSame(3, DB::table('pending_manual_discounts')->where('staff_user_id', $this->staff->id)->count());
        $this->assertEquals(10.0, $this->dashboardCalculate(['sessionToken' => $first], $token)->json('data.manualDiscount'));
        $this->assertEquals(3.0, $this->dashboardCalculate(['sessionToken' => $second], $token)->json('data.manualDiscount'));
        $this->assertEquals(0.0, $this->dashboardCalculate(['sessionToken' => $third], $token)->json('data.manualDiscount'));

        $this->dashboardCalculate(['sessionToken' => $second, 'manualDiscount' => 4], $token)->assertOk();
        $this->assertEquals(10.0, $this->dashboardCalculate(['sessionToken' => $first], $token)->json('data.manualDiscount'));
        $this->assertEquals(4.0, $this->dashboardCalculate(['sessionToken' => $second], $token)->json('data.manualDiscount'));
    }

    /** Forged tokens, and other staff members' or stores' sessions, are never usable. */
    public function test_forged_and_foreign_sessions_are_refused(): void
    {
        $token = $this->staffToken();
        $mine = $this->startDiscountSession(10, $token);

        $this->dashboardCalculate(['sessionToken' => str_repeat('a', 64)], $token)->assertStatus(404);
        $this->dashboardCalculate(['sessionToken' => str_repeat('a', 64), 'manualDiscount' => 5], $token)->assertStatus(404);

        // A colleague with add_order cannot use or change my session.
        $colleague = CentralUser::on('central')->findOrFail($this->staffMember('colleague@example.test', 1, ['add_order']));
        $colleagueToken = $this->tokenFor($colleague);
        $this->dashboardCalculate(['sessionToken' => $mine], $colleagueToken)->assertStatus(404);
        $this->dashboardCalculate(['sessionToken' => $mine, 'manualDiscount' => 50], $colleagueToken)->assertStatus(404);
        $this->assertEquals(10.0, (float) DB::table('pending_manual_discounts')->value('discount_amount'));

        // My own session saved for another store (legacy store 5) is not this store's.
        [$foreign, $hash] = \App\Models\PendingManualDiscount::newToken();
        DB::table('pending_manual_discounts')->insert([
            'token_hash' => $hash, 'store_id' => self::OTHER_STORE_ID, 'staff_user_id' => $this->staff->id,
            'discount_amount' => 50, 'currency_code' => 'USD', 'exchange_rate' => 1, 'expires_at' => now()->addHour(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->dashboardCalculate(['sessionToken' => $foreign], $token)->assertStatus(404);

        // Required fields: one of sessionToken, manualDiscount or orderId; no negative discount.
        $this->dashboardCalculate([], $token)->assertStatus(422);
        $this->dashboardCalculate(['manualDiscount' => null], $token)->assertStatus(422);
        $this->dashboardCalculate(['manualDiscount' => -1], $token)->assertStatus(422);
        $this->dashboardCalculate(['sessionToken' => $mine, 'manualDiscount' => -1], $token)->assertStatus(422);
        $this->assertSame(2, DB::table('pending_manual_discounts')->count());
        $this->assertEquals(10.0, (float) DB::table('pending_manual_discounts')->where('staff_user_id', $this->staff->id)->where('store_id', self::STORE_ID)->value('discount_amount'));
    }

    /** Expired sessions are refused; starting a session removes only the caller's expired ones. */
    public function test_expired_sessions(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);
        DB::table('pending_manual_discounts')->update(['expires_at' => now()->subMinute()]);

        $this->dashboardCalculate(['sessionToken' => $session], $token)->assertStatus(410);
        $this->dashboardCalculate(['sessionToken' => $session, 'manualDiscount' => 5], $token)->assertStatus(410);

        // A colleague's expired session stays; mine is removed when I start a new one.
        $colleague = CentralUser::on('central')->findOrFail($this->staffMember('colleague@example.test', 1, ['add_order']));
        [, $hash] = \App\Models\PendingManualDiscount::newToken();
        DB::table('pending_manual_discounts')->insert([
            'token_hash' => $hash, 'store_id' => self::STORE_ID, 'staff_user_id' => $colleague->id,
            'discount_amount' => 5, 'currency_code' => 'USD', 'exchange_rate' => 1, 'expires_at' => now()->subMinute(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->startDiscountSession(4, $token);
        $this->assertSame(1, DB::table('pending_manual_discounts')->where('staff_user_id', $colleague->id)->count());
        $this->assertSame(1, DB::table('pending_manual_discounts')->where('staff_user_id', $this->staff->id)->count());

        // Each use extends a session (the login token itself lasts a day, so a fresh one per step).
        $this->travel(11)->hours();
        $newest = $this->startDiscountSession(2, $this->staffToken());
        $this->travel(11)->hours();
        $this->dashboardCalculate(['sessionToken' => $newest], $this->staffToken())->assertOk();
        $this->travel(11)->hours();
        $this->dashboardCalculate(['sessionToken' => $newest], $this->staffToken())->assertOk();
    }

    /** The saved discount is capped as the draft will store it. */
    public function test_the_saved_discount_never_exceeds_the_merchandise(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(500, $token);

        $data = $this->dashboardCalculate(['sessionToken' => $session], $token)->json('data');
        $this->assertEquals(75.61, $data['manualDiscount']);
        $this->assertEquals(12.5, $data['amountDecimal']);

        $data = $this->dashboardCalculate(['sessionToken' => $session, 'coupon' => $this->coupon('SAVE5', 'per_total_discount', 5)], $token)->json('data');
        $this->assertEquals(70.61, $data['manualDiscount']);
        $this->assertEquals(12.5, $data['amountDecimal']);
    }

    // ------------------------------------------------------------ draft creation

    /** Existing customer: the session's discount is transferred, its session (only) cleared. */
    public function test_an_existing_customer_draft_takes_its_sessions_discount(): void
    {
        $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);
        $other = $this->startDiscountSession(3, $token);

        $created = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session, 'manualDiscount' => 999]), $token);
        $this->assertSame(200, $created->status(), $created->getContent());

        $draft = $this->latestDraft();
        $this->assertEquals(10.0, (float) $draft->manual_discount);
        $this->assertSame('USD', $draft->currency_code);
        $this->assertSame((int) $this->shopper->id, (int) $draft->user_id);
        // The existing per-product manual discount records.
        $this->assertSame([10.0], DB::table('manual_discounts')->where('order_id', $draft->id)->pluck('discount_amount')->map(fn ($v) => (float) $v)->unique()->values()->all());

        // Only this workflow's session is cleared.
        $this->assertNull($this->sessionRow($session));
        $this->assertNotNull($this->sessionRow($other));
        $this->assertEquals(3.0, $this->dashboardCalculate(['sessionToken' => $other], $token)->json('data.manualDiscount'));

        // A retry with the used session cannot create a second discounted draft.
        $retry = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session]), $token);
        $this->assertSame(422, $retry->status(), $retry->getContent());
        $this->assertSame(2, DB::table('orders')->where('is_draft', 1)->count()); // the fixture draft + this one
    }

    /**
     * Dashboard "Customize > Manually set the price": the dashboard
     * order-calculate prices the line at the staff price, and the placed
     * order keeps that price. web/orders/order-calculate never reads a price.
     */
    public function test_a_dashboard_custom_item_price_is_calculated_and_stored(): void
    {
        $customLines = [['product_id' => self::LAMP, 'quantity' => 2, 'price' => 20]];
        $token = $this->staffToken();
        $this->shopperToken();

        // Storefront endpoint: catalog price only (75.61 + 12.50), even with a staff token and "type": "dashboard" (2 x 75.61 + 12.50).
        $this->assertSame(8811, $this->calculate(['products' => [['product_id' => self::LAMP, 'quantity' => 1, 'price' => 1]]])->json('data.amount'));
        $this->assertSame(16372, $this->calculate(['type' => 'dashboard', 'manualDiscount' => 10, 'products' => $customLines], $token)->json('data.amount'));

        $calculated = $this->dashboardCalculate(['manualDiscount' => 10, 'products' => $customLines], $token);
        $calculated->assertOk();
        // 2 x 20.00 + 12.50 - 10.00
        $this->assertSame(4250, $calculated->json('data.amount'));
        $this->assertEquals(20.0, $calculated->json('data.items.0.convertedPrice'));
        $this->assertEquals(40.0, $calculated->json('data.items.0.lineTotal'));

        $created = $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $this->draftPayload([
            'customerId' => $this->customerId,
            'sessionToken' => $calculated->json('data.sessionToken'),
            'amount' => 4250,
            'products' => $customLines,
        ]), $token);
        $this->assertSame(200, $created->status(), $created->getContent());

        $draft = $this->latestDraft();
        $this->assertEquals(42.5, (float) $draft->total_amount);
        $this->assertEquals(20.0, (float) DB::table('order_items')->where('order_id', $draft->id)->value('price'));
        $this->assertEquals(20.0, (float) DB::table('order_cart_item_products')->where('order_id', $draft->id)->value('price'));

        // The customer opens the draft link: the storefront prices the line at
        // the draft's saved staff price (never a price the shopper sends).
        $shopperToken = $this->shopperToken();
        $quoteToken = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + strlen('quoteToken='));
        $this->app['auth']->forgetGuards();
        $loaded = $this->postJson('/api/web/cart/load-saved-quote', ['quoteToken' => $quoteToken],
            ['X-Store-Hash' => self::STORE_HASH, 'Authorization' => 'Bearer ' . $shopperToken]);
        $this->assertSame(200, $loaded->status(), $loaded->getContent());

        $shopperLines = [['product_id' => self::LAMP, 'quantity' => 2, 'price' => 999]];
        $data = $this->calculate(['products' => $shopperLines], $shopperToken)->json('data');
        // 2 x 20.00 + 12.50 - 10.00 (the draft's discount)
        $this->assertSame(4250, $data['amount']);
        $this->assertEquals(20.0, $data['items'][0]['convertedPrice']);

        // Another currency: the draft's USD price converted (20.00 x 0.9), like its discount (9.00).
        $data = $this->calculate([
            'products' => $shopperLines,
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9'],
        ], $shopperToken)->json('data');
        $this->assertEquals(18.0, $data['items'][0]['convertedPrice']);
        $this->assertEquals(9.0, $data['manualDiscount']);

        // A shopper without that draft gets the catalog price.
        $this->assertSame(16372, $this->calculate(['products' => $shopperLines])->json('data.amount'));
    }

    /**
     * Each draft's coupon is tied to its own quote (the draft link reads it by
     * draft_token), also when the customer's earlier draft used the same
     * coupon; a draft without a coupon takes none.
     */
    public function test_every_draft_gets_its_own_coupon_on_the_storefront(): void
    {
        $token = $this->staffToken();
        $this->shopperToken();
        $coupon = $this->coupon('SAVE5', 'per_total_discount', 5);

        $quoteTokens = [];
        foreach ([1, 2] as $round) {
            $calculated = $this->dashboardCalculate(['manualDiscount' => 0, 'coupon' => $coupon], $token);
            $calculated->assertOk();
            $created = $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $this->draftPayload([
                'customerId' => $this->customerId,
                'sessionToken' => $calculated->json('data.sessionToken'),
                'amount' => $calculated->json('data.amount'),
                'coupon' => $coupon,
            ]), $token);
            $this->assertSame(200, $created->status(), $created->getContent());
            $draft = $this->latestDraft();
            $quoteTokens[$round] = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + 11);
        }

        foreach ($quoteTokens as $quoteToken) {
            $this->assertSame('SAVE5', DB::table('coupon_usages')->where('draft_token', $quoteToken)->where('is_delete', 0)->value('coupon_code'));
        }

        // Dashboard order detail: the coupon's id with its code.
        $owner = CentralUser::on('central')->where('email', 'owner@example.test')->firstOrFail();
        $shown = $this->dashboard('GET', '/api/dashboard/orders/show-order/' . $this->latestDraft()->id . '?isDraft=1', [], $this->tokenFor($owner));
        $this->assertSame(200, $shown->status(), $shown->getContent());
        $this->assertSame('SAVE5', $shown->json('data.couponCode'));
        $this->assertSame($coupon['id'], $shown->json('data.couponId'));

        // A draft without a coupon: no coupon row is tied to it.
        $plain = $this->dashboardCalculate(['manualDiscount' => 0], $token);
        $created = $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $this->draftPayload([
            'customerId' => $this->customerId,
            'sessionToken' => $plain->json('data.sessionToken'),
            'amount' => $plain->json('data.amount'),
        ]), $token);
        $this->assertSame(200, $created->status(), $created->getContent());
        $draft = $this->latestDraft();
        $plainToken = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + 11);
        $this->assertSame(0, DB::table('coupon_usages')->where('draft_token', $plainToken)->count());
    }

    /**
     * The draft link keeps the merchant's shipping (here a custom courier the
     * storefront cannot quote) while the quote is unchanged; changed lines or
     * another shipping method are quoted as usual.
     */
    public function test_a_draft_keeps_its_shipping_on_the_storefront(): void
    {
        $token = $this->staffToken();
        $this->shopperToken();
        $custom = ['method' => 'custom', 'name' => 'Courier', 'cost' => 25];

        $calculated = $this->dashboardCalculate(['manualDiscount' => 0, 'shippingMethod' => $custom], $token);
        $calculated->assertOk();
        // 75.61 + 25.00
        $this->assertSame(10061, $calculated->json('data.amount'));

        $created = $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $this->draftPayload([
            'customerId' => $this->customerId,
            'sessionToken' => $calculated->json('data.sessionToken'),
            'amount' => 10061,
            'shippingMethod' => $custom,
        ]), $token);
        $this->assertSame(200, $created->status(), $created->getContent());
        $draft = $this->latestDraft();
        $this->assertEquals(25.0, (float) $draft->shipping_cost);

        $shopperToken = $this->shopperToken();
        $quoteToken = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + strlen('quoteToken='));
        $this->app['auth']->forgetGuards();
        $loaded = $this->postJson('/api/web/cart/load-saved-quote', ['quoteToken' => $quoteToken],
            ['X-Store-Hash' => self::STORE_HASH, 'Authorization' => 'Bearer ' . $shopperToken]);
        $this->assertSame(200, $loaded->status(), $loaded->getContent());

        // The draft's lines, no method chosen on the storefront: the draft's shipping.
        $data = $this->calculate(['method_id' => null, 'service_type' => null, 'destination' => []], $shopperToken)->json('data');
        $this->assertSame(10061, $data['amount']);
        $this->assertEquals(25.0, $data['shippingCost']);

        // Another currency: converted like the draft's prices (25.00 x 0.9).
        $data = $this->calculate([
            'method_id' => null, 'service_type' => null, 'destination' => [],
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9'],
        ], $shopperToken)->json('data');
        $this->assertEquals(22.5, $data['shippingCost']);

        // Another method picked: quoted (flat 12.50).
        $this->assertSame(8811, $this->calculate([], $shopperToken)->json('data.amount'));

        // Changed quantity: no draft shipping (none chosen yet).
        $changed = $this->calculate([
            'method_id' => null, 'service_type' => null, 'destination' => [],
            'products' => [['product_id' => self::LAMP, 'quantity' => 2]],
        ], $shopperToken)->json('data');
        $this->assertEquals(0.0, (float) $changed['shippingCost']);

        // A shopper without the draft never gets it.
        $this->assertEquals(0.0, (float) $this->calculate(['method_id' => null, 'service_type' => null, 'destination' => []])->json('data.shippingCost'));
    }

    /**
     * DELETE /api/dashboard/orders/drafts/{id}: the draft is soft deleted and
     * its quote closed (the shopper is back on the normal cart); placed orders
     * and other stores' drafts are never deleted.
     */
    public function test_staff_delete_a_draft_order_only(): void
    {
        $shopperToken = $this->shopperToken();
        $creatorToken = $this->staffToken();
        // Deleting needs Delete Orders (Restorable) or Delete Orders (Permanently).
        $token = $this->tokenFor(CentralUser::on('central')->findOrFail(
            $this->staffMember('deleter@example.test', 1, ['add_order', 'delete_orders_restorable'])));
        $session = $this->startDiscountSession(10, $token);
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session]), $token)->assertOk();
        $draft = $this->latestDraft();
        $quoteToken = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + strlen('quoteToken='));

        // The customer has opened the quote: the draft is their current cart.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/web/cart/load-saved-quote', ['quoteToken' => $quoteToken],
            ['X-Store-Hash' => self::STORE_HASH, 'Authorization' => 'Bearer ' . $shopperToken])->assertOk();
        $this->assertEquals(10.0, $this->calculate([], $shopperToken)->json('data.manualDiscount'));

        // A placed order with a number is never deleted here.
        $placed = DB::table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'order_number' => '5001', 'is_draft' => 0, 'status' => 'Awaiting Payment',
            'customer_id' => $this->customerId, 'total_amount' => 10, 'shipping_cost' => 0,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([(string) $placed, '5001'] as $id) {
            $this->dashboard('DELETE', '/api/dashboard/orders/drafts/' . $id, [], $token)->assertStatus(404);
        }
        $this->assertNull(DB::table('orders')->where('id', $placed)->value('deleted_at'));

        // Staff without a delete permission cannot delete, add_order included.
        $viewer = CentralUser::on('central')->findOrFail($this->staffMember('viewer@example.test', 1, ['view_orders']));
        $this->dashboard('DELETE', '/api/dashboard/orders/drafts/' . $draft->id, [], $this->tokenFor($viewer))->assertStatus(403);
        $this->dashboard('DELETE', '/api/dashboard/orders/drafts/' . $draft->id, [], $creatorToken)->assertStatus(403);
        $this->assertNull(DB::table('orders')->where('id', $draft->id)->value('deleted_at'));

        $deleted = $this->dashboard('DELETE', '/api/dashboard/orders/drafts/' . $draft->id, [], $token);
        $deleted->assertOk()->assertJson(['status' => true, 'message' => 'Draft order deleted.', 'data' => ['id' => (int) $draft->id]]);

        // Soft deleted, with its items kept; gone from the draft list.
        $this->assertNotNull(DB::table('orders')->where('id', $draft->id)->value('deleted_at'));
        $this->assertGreaterThan(0, DB::table('order_items')->where('order_id', $draft->id)->count());
        $owner = CentralUser::on('central')->where('email', 'owner@example.test')->firstOrFail();
        $listed = $this->dashboard('GET', '/api/dashboard/orders/list-drafts', [], $this->tokenFor($owner));
        $this->assertSame(200, $listed->status(), $listed->getContent());
        $listed = $listed->json('data');
        $this->assertNotContains((int) $draft->id, array_map(fn ($row) => (int) $row['id'], $listed));

        // The quote is closed: no draft cart rows left, the shopper is on the normal cart.
        $this->assertSame(0, DB::table('carts')->where('quote_token', $quoteToken)->whereNull('deleted_at')->count());
        $this->assertSame(0, DB::table('user_cart_contexts')->where('quote_token', $quoteToken)->count());
        $data = $this->calculate([], $shopperToken)->json('data');
        $this->assertEquals(0.0, $data['manualDiscount']);
        $this->assertSame(8811, $data['amount']);

        // The other fixture draft is untouched; deleting again is 404.
        $this->assertNull(DB::table('orders')->where('id', $this->draft)->value('deleted_at'));
        $this->dashboard('DELETE', '/api/dashboard/orders/drafts/' . $draft->id, [], $token)->assertStatus(404);
    }

    /** New customer: the same, in the session's currency. */
    public function test_a_new_customer_draft_takes_its_sessions_discount(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(9, $token, ['selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9']]);

        $created = $this->dashboard('POST', '/api/dashboard/orders/new-customer', $this->draftPayload([
            'email' => 'new.customer@example.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
            'firstName' => 'Alan', 'lastName' => 'Turing',
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => 0.9],
            'amount' => 7030,   // 68.05 + 11.25 - 9.00
            'sessionToken' => $session,
            'manualDiscount' => 999,
        ]), $token);
        $this->assertSame(200, $created->status(), $created->getContent());

        $draft = $this->latestDraft();
        $this->assertEquals(9.0, (float) $draft->manual_discount);
        $this->assertSame('EUR', $draft->currency_code);
        $this->assertNull($this->sessionRow($session));
    }

    /** Only sessionToken is part of the API: a snake_case session_token is ignored everywhere. */
    public function test_a_snake_case_session_token_is_not_read(): void
    {
        $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);

        // Alone it selects no mode: the error names sessionToken.
        $missing = $this->dashboardCalculate(['session_token' => $session], $token);
        $missing->assertStatus(422)
            ->assertJsonPath('message', 'sessionToken, manualDiscount or orderId is required.')
            ->assertJsonValidationErrors(['sessionToken']);
        $this->assertArrayNotHasKey('session_token', $missing->json('errors'));

        // With manualDiscount it starts a new session; the first one is unchanged.
        $data = $this->dashboardCalculate(['session_token' => $session, 'manualDiscount' => 4], $token)->json('data');
        $this->assertNotSame($session, $data['sessionToken']);
        $this->assertArrayNotHasKey('session_token', $data);
        $this->assertEquals(10.0, (float) $this->sessionRow($session)->discount_amount);

        // A draft save with session_token only has no manual discount, and the session stays.
        $saved = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session, 'amount' => 8811]), $token);
        $this->assertSame(200, $saved->status(), $saved->getContent());
        $this->assertEquals(0.0, (float) $this->latestDraft()->manual_discount);
        $this->assertNotNull($this->sessionRow($session));
    }

    /** A failed save keeps the session for a retry, which applies the discount once. */
    public function test_a_failed_draft_keeps_its_session_for_a_retry(): void
    {
        $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);

        // The draft total does not match (the shopper-facing amount changed): nothing is saved.
        $failed = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session, 'amount' => 8811]), $token);
        $this->assertSame(422, $failed->status(), $failed->getContent());
        $row = $this->sessionRow($session);
        $this->assertNotNull($row);
        $this->assertNull($row->claimed_at);

        $retry = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session]), $token);
        $this->assertSame(200, $retry->status(), $retry->getContent());
        $this->assertEquals(10.0, (float) $this->latestDraft()->manual_discount);
        $this->assertSame(2, DB::table('orders')->where('is_draft', 1)->count());
        $this->assertNull($this->sessionRow($session));
    }

    /** A session being used by another submission cannot be used twice. */
    public function test_a_claimed_session_cannot_create_a_second_draft(): void
    {
        $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);
        DB::table('pending_manual_discounts')->update(['claimed_at' => now()]);

        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session]), $token)->assertStatus(409);
        $this->assertSame(1, DB::table('orders')->where('is_draft', 1)->count());
        $this->assertNotNull($this->sessionRow($session));

        // An abandoned claim lapses.
        DB::table('pending_manual_discounts')->update(['claimed_at' => now()->subMinutes(5)]);
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session]), $token)->assertOk();
    }

    /** Draft creation checks the session itself: another staff member's, a forged or no session. */
    public function test_draft_creation_validates_the_session(): void
    {
        $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);
        $colleague = CentralUser::on('central')->findOrFail($this->staffMember('colleague@example.test', 1, ['add_order']));

        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session]), $this->tokenFor($colleague))->assertStatus(422);
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => str_repeat('b', 64)]), $token)->assertStatus(422);
        $this->assertNotNull($this->sessionRow($session));
        $this->assertSame(1, DB::table('orders')->where('is_draft', 1)->count());

        // No session: no manual discount, whatever the request says.
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'manualDiscount' => 25, 'amount' => 8811]), $token)->assertOk();
        $this->assertEquals(0.0, (float) $this->latestDraft()->manual_discount);
    }

    // ------------------------------------------------------------ existing drafts

    /** After creation: the draft's saved discount, by orderId (staff) or the draft link (customer). */
    public function test_an_existing_draft_keeps_its_saved_discount_without_a_session(): void
    {
        $shopperToken = $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'sessionToken' => $session]), $token)->assertOk();
        $draft = $this->latestDraft();

        // Staff reopen it: no session needed; updated inputs keep the saved discount.
        $data = $this->dashboardCalculate(['orderId' => (string) $draft->id, 'manualDiscount' => 999], $token)->json('data');
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertSame(7811, $data['amount']);
        $this->assertArrayNotHasKey('sessionToken', $data);
        $this->assertArrayNotHasKey('session_token', $data);
        // EUR: 2 x 68.05 + 11.25 - coupon 5.00 (a EUR coupon) - 9.00 (10 USD)
        $data = $this->dashboardCalculate([
            'orderId' => (string) $draft->id,
            'products' => [['product_id' => self::LAMP, 'quantity' => 2]],
            'coupon' => $this->coupon('SAVE5', 'per_total_discount', 5, 'EUR'),
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9'],
        ], $token)->json('data');
        $this->assertEquals(9.0, $data['manualDiscount']);
        $this->assertEquals(133.35, $data['amountDecimal']);

        // The customer opens the existing draft link (unchanged): the draft's discount, never a client value.
        $this->assertStringContainsString('quoteToken=', (string) $draft->isdrafturl);
        $quoteToken = substr((string) $draft->isdrafturl, strpos((string) $draft->isdrafturl, 'quoteToken=') + strlen('quoteToken='));
        $this->app['auth']->forgetGuards();
        $loaded = $this->postJson('/api/web/cart/load-saved-quote', ['quoteToken' => $quoteToken],
            ['X-Store-Hash' => self::STORE_HASH, 'Authorization' => 'Bearer ' . $shopperToken]);
        $this->assertSame(200, $loaded->status(), $loaded->getContent());
        $data = $this->calculate(['manualDiscount' => 999], $shopperToken)->json('data');
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertSame(7811, $data['amount']);
    }

    /** Staff recalculation of an existing draft reads the discount from the database. */
    public function test_existing_draft_recalculation_reads_the_database(): void
    {
        $token = $this->staffToken();

        $response = $this->dashboardCalculate(['orderId' => (string) $this->draft, 'manualDiscount' => 999], $token);
        $response->assertOk();
        $this->assertEquals(10.0, $response->json('data.manualDiscount'));
        $this->assertTrue($response->json('data.calculationRecorded'));

        DB::table('orders')->where('id', $this->draft)->update(['manual_discount' => 9, 'currency_code' => 'EUR', 'exchange_rate' => 0.9]);
        $this->assertEquals(10.0, $this->dashboardCalculate(['orderId' => (string) $this->draft], $token)->json('data.manualDiscount'));
        $jpy = $this->dashboardCalculate(['orderId' => (string) $this->draft, 'selectedCurrency' => ['id' => $this->jpy, 'exchangeRate' => '150']], $token)->json('data');
        $this->assertEquals(1500.0, $jpy['manualDiscount']);
        $this->assertSame(11342 + 1875 - 1500, $jpy['amount']);

        // Another store's draft, or a placed order, is not found.
        $otherDraft = $this->draftOrder(self::OTHER_STORE_ID, 30.00);
        $this->dashboardCalculate(['orderId' => (string) $otherDraft], $token)->assertStatus(404);
        DB::table('orders')->where('id', $this->draft)->update(['is_draft' => 0, 'order_number' => '1001']);
        $this->dashboardCalculate(['orderId' => (string) $this->draft], $token)->assertStatus(404);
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
        $this->dashboardCalculate(['orderId' => (string) $this->draft], $this->staffToken())->assertOk();

        Http::assertNothingSent();
    }

    /** The selected FedEx service only: one rate request, not one per enabled service. */
    public function test_a_fedex_selection_requests_only_its_service(): void
    {
        $data = $this->dashboardCalculate(['method_id' => self::FEDEX, 'service_type' => 'FEDEX_2_DAY', 'orderId' => (string) $this->draft], $this->staffToken())->json('data');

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

    /**
     * Dashboard get-shipping-rates with the order's products follows the
     * storefront rules exactly (same zone, methods, product shipping rules,
     * FedEx), and every rate it lists is accepted by order-calculate and
     * both order endpoints at the listed amount:
     *  - a regular product: FedEx services (FEDEX_2_DAY 22.00);
     *  - regular + fixed-cost product: FedEx ships the regular product, the
     *    fixed cost is added once (22.00 + 3.00);
     *  - fixed-cost products only: one option carrying the fixed costs
     *    (2 x 3.00) and no FedEx, as on the storefront (a browser-calculated
     *    package, which listed FedEx there, is refused: products are required).
     * An unavailable service or method is still refused.
     */
    public function test_dashboard_rates_follow_storefront_rules_and_listed_rates_are_accepted(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->where('id', $this->mug)->update(['fixed_shipping_cost' => 3.00]);
        $this->shopperToken(); // the customer's account
        $token = $this->staffToken();
        $destination = ['country_code' => 'US', 'state' => 'CA', 'city' => 'Karachi', 'postal_code' => '93313'];
        $order = [
            'isMultiAddress' => false, 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => '1.000000'],
            'coupon' => null, 'destination' => $destination, 'type' => 'dashboard', 'manualDiscount' => 0,
        ];
        $billing = [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
        ];
        $dashboardRates = fn (array $body) => collect($this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', $body + [
            'destination' => $destination, 'currency' => 'USD',
        ], $token)->assertOk()->json('data.rates.rates'))
            ->map(fn ($rate) => [$rate['method_id'], $rate['service_type'], (float) $rate['total_charge']])->values()->all();

        foreach ([
            'regular' => [[['product_id' => self::LAMP, 'quantity' => 1]], [self::FEDEX, 'FEDEX_2_DAY', 22.00]],
            'regular + fixed' => [[['product_id' => self::LAMP, 'quantity' => 1], ['product_id' => $this->mug, 'quantity' => 1]], [self::FEDEX, 'FEDEX_2_DAY', 25.00]],
            'fixed only' => [[['product_id' => $this->mug, 'quantity' => 2]], [self::FLAT, 'flat_rate', 6.00]],
        ] as $label => [$products, [$methodId, $serviceType, $charge]]) {
            $listed = $dashboardRates(['products' => $products]);

            // Identical to the storefront endpoint quoting the same items
            // from a cart (same zone, methods and product rules).
            DB::table('carts')->delete();
            foreach ($products as $line) {
                DB::table('carts')->insert(['store_id' => self::STORE_ID, 'session_id' => 'parity-guest', 'product_id' => $line['product_id'],
                    'quantity' => $line['quantity'], 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->app['auth']->forgetGuards();
            $storefront = collect($this->postJson('/api/web/checkout/get-shipping-rates', ['destination' => $destination, 'currency' => 'USD'],
                ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'parity-guest'])->assertOk()->json('data.rates.rates'))
                ->map(fn ($rate) => [$rate['method_id'], $rate['service_type'], (float) $rate['total_charge']])->values()->all();
            $this->assertSame($storefront, $listed, "{$label}: dashboard and storefront rates differ");
            $this->assertContains([$methodId, $serviceType, $charge], $listed, $label);

            $select = ['method_id' => $methodId, 'service_type' => $serviceType, 'products' => $products];
            $calculated = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order + $select, $token);
            $this->assertSame(200, $calculated->status(), "{$label}: " . $calculated->getContent());
            $this->assertEquals($charge, $calculated->json('data.shippingCost'), $label);

            foreach (['existing-customer', 'new-customer'] as $endpoint) {
                $session = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order + $select, $token);
                $body = $order + $select + [
                    'sessionToken' => $session->json('data.sessionToken'),
                    'amount' => $session->json('data.amount'),
                    'paymentMethod' => ['method' => 'manual_payment', 'emailInvoice' => false],
                    'billingInformation' => $billing,
                ] + ($endpoint === 'existing-customer'
                    ? ['customerId' => $this->customerId]
                    : ['email' => str_replace([' ', '+'], '', $label) . ".{$endpoint}@example.test", 'password' => 'secret123', 'password_confirmation' => 'secret123',
                        'firstName' => 'Grace', 'lastName' => 'Hopper']);
                $placed = $this->dashboard('POST', "/api/dashboard/orders/{$endpoint}", $body, $token);
                $this->assertSame(200, $placed->status(), "{$label} {$endpoint}: " . $placed->getContent());
                $this->assertEquals($charge, (float) DB::table('orders')->where('is_draft', 0)->orderByDesc('id')->value('shipping_cost'), "{$label} {$endpoint}");
            }
        }

        // Fixed-cost products only: no FedEx, as on the storefront. A
        // browser-calculated package (which used to list FedEx here) is no
        // longer accepted: the dashboard sends its products.
        $fixedOnly = [['product_id' => $this->mug, 'quantity' => 2]];
        $this->assertNotContains(self::FEDEX, array_column($dashboardRates(['products' => $fixedOnly]), 0));
        $this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', [
            'destination' => $destination, 'currency' => 'USD', 'package' => ['total_weight' => 2, 'item_count' => 2, 'order_total' => 40],
        ], $token)->assertStatus(422)->assertJsonValidationErrors(['products']);

        // Still refused: FedEx for fixed-cost products only, a service FedEx
        // does not offer, an unknown method, a method with another's service.
        // FedEx stops offering Ground from here on: the successful Ground
        // quote above (kept for FEDEX_RATE_CACHE_TTL) is cleared first.
        \Illuminate\Support\Facades\Cache::flush();
        $this->failingService = 'FEDEX_GROUND';
        $lamp = [['product_id' => self::LAMP, 'quantity' => 1]];
        foreach ([
            ['method_id' => self::FEDEX, 'service_type' => 'FEDEX_2_DAY', 'products' => $fixedOnly],
            ['method_id' => self::FEDEX, 'service_type' => 'FEDEX_GROUND', 'products' => $lamp],
            ['method_id' => 999, 'service_type' => 'flat_rate', 'products' => $lamp],
            ['method_id' => self::FLAT, 'service_type' => 'FEDEX_2_DAY', 'products' => $lamp],
        ] as $invalid) {
            $response = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order + $invalid, $token);
            $this->assertSame(422, $response->status(), json_encode($invalid) . ' ' . $response->getContent());
        }
    }

    /**
     * The dashboard's optional staff `price` (order-calculate's format) is
     * interpreted the same way by get-shipping-rates, order-calculate and
     * order creation: it moves price-based shipping (order-total ranges, the
     * free-shipping minimum), never the product's weight, fixed shipping
     * cost or FedEx eligibility. Checked with and without `price: 2600`.
     */
    public function test_a_dashboard_custom_price_drives_price_based_shipping_consistently(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('products')->where('id', $this->mug)->update(['fixed_shipping_cost' => 3.00]);
        $zone = (int) DB::table('shipping_methods')->where('id', self::FLAT)->value('shipping_zone_id');
        DB::table('shipping_methods')->insert([
            $this->method(46, $zone, 'flat_rate_weight', 'By weight', [
                'charge_shipping_by' => 'by_weight', 'default_shipping_cost' => 5.00,
                'ranges' => json_encode([['from' => 0, 'up_to' => 10, 'cost' => 2.00]]),
            ]),
            $this->method(47, $zone, 'flat_rate_weight', 'By order total', [
                'charge_shipping_by' => 'by_order_total', 'default_shipping_cost' => null,
                'ranges' => json_encode([['from' => 0, 'up_to' => 100, 'cost' => 10.00], ['from' => 100, 'up_to' => 1000000, 'cost' => 4.00]]),
            ]),
        ]);
        $this->shopperToken(); // the customer's account
        $token = $this->staffToken();
        $destination = ['country_code' => 'US', 'state' => 'CA', 'city' => 'Karachi', 'postal_code' => '93313'];
        $order = [
            'isMultiAddress' => false, 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => '1.000000'],
            'coupon' => null, 'destination' => $destination, 'type' => 'dashboard', 'manualDiscount' => 0,
        ];
        $billing = [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
        ];

        foreach ([
            // Catalog price 75.61: under the free-shipping minimum (80), first range.
            'lamp, catalog price' => [[['product_id' => self::LAMP, 'quantity' => 1]],
                [[self::FLAT, 'flat_rate', 12.50], [46, 'flat_rate_weight', 2.00], [47, 'flat_rate_weight', 10.00], [self::FEDEX, 'FEDEX_2_DAY', 22.00]], [self::FREE]],
            // Staff price 2600: free shipping applies, second order-total range;
            // weight and FedEx unchanged.
            'lamp, price 2600' => [[['product_id' => self::LAMP, 'quantity' => 1, 'price' => 2600]],
                [[self::FREE, 'free_shipping', 0.00], [self::FLAT, 'flat_rate', 12.50], [46, 'flat_rate_weight', 2.00], [47, 'flat_rate_weight', 4.00], [self::FEDEX, 'FEDEX_2_DAY', 22.00]], []],
            // Fixed-cost product, catalog price 20: one option with its 3.00.
            'mug, catalog price' => [[['product_id' => $this->mug, 'quantity' => 1]],
                [[self::FLAT, 'flat_rate', 3.00]], [self::FEDEX, self::FREE]],
            // Fixed-cost product, price 2600: the free-shipping method carries
            // it (its fixed cost ships free there, as on the storefront).
            'mug, price 2600' => [[['product_id' => $this->mug, 'quantity' => 1, 'price' => 2600]],
                [[self::FREE, 'free_shipping', 0.00]], [self::FEDEX]],
        ] as $label => [$products, $expected, $absent]) {
            $listed = collect($this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', [
                'destination' => $destination, 'currency' => 'USD', 'products' => $products,
            ], $token)->assertOk()->json('data.rates.rates'))
                ->map(fn ($rate) => [$rate['method_id'], $rate['service_type'], (float) $rate['total_charge']])->values()->all();

            foreach ($expected as $rate) {
                $this->assertContains($rate, $listed, $label);
            }
            foreach ($absent as $methodId) {
                $this->assertNotContains($methodId, array_column($listed, 0), $label);
            }

            // Every listed rate is the one order-calculate charges.
            foreach ($listed as [$methodId, $serviceType, $charge]) {
                $calculated = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order + [
                    'method_id' => $methodId, 'service_type' => $serviceType, 'products' => $products,
                ], $token);
                $this->assertSame(200, $calculated->status(), "{$label} {$methodId}/{$serviceType}: " . $calculated->getContent());
                $this->assertEquals($charge, $calculated->json('data.shippingCost'), "{$label} {$methodId}/{$serviceType}");
            }

            // Order creation accepts it (the price-dependent method).
            [$methodId, $serviceType, $charge] = collect($expected)->firstWhere(0, 47) ?? $expected[0];
            $session = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order + [
                'method_id' => $methodId, 'service_type' => $serviceType, 'products' => $products,
            ], $token);
            $placed = $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $order + [
                'method_id' => $methodId, 'service_type' => $serviceType, 'products' => $products,
                'sessionToken' => $session->json('data.sessionToken'), 'amount' => $session->json('data.amount'),
                'customerId' => $this->customerId, 'billingInformation' => $billing,
                'paymentMethod' => ['method' => 'manual_payment', 'emailInvoice' => false],
            ], $token);
            $this->assertSame(200, $placed->status(), "{$label}: " . $placed->getContent());
            $this->assertEquals($charge, (float) DB::table('orders')->where('is_draft', 0)->orderByDesc('id')->value('shipping_cost'), $label);
        }
    }

    // ------------------------------------------------------------ helpers

    /** POST order-calculate; $token is sent as a Bearer token (central or tenant). */
    /**
     * The dashboard sends the shipping selection in camelCase (methodId,
     * serviceType, destination.countryCode / postalCode), as order-calculate
     * accepts it. Both order endpoints must quote the same rate and accept
     * the calculated amount; a wrong amount is still refused.
     */
    public function test_dashboard_orders_charge_the_order_calculate_amount_with_camel_case_shipping_keys(): void
    {
        // Ship by weight: range (0 – 10) 2.00 (the default 5.00 applies only
        // when no range matches) + fixed method handling fee 1.50 = 3.50 USD.
        $zone = (int) DB::table('shipping_methods')->where('id', self::FLAT)->value('shipping_zone_id');
        DB::table('shipping_zones')->where('id', $zone)->update(['handling_fee_type' => 'per_method']);
        DB::table('shipping_methods')->insert($this->method(46, $zone, 'flat_rate_weight', 'Freight', [
            'charge_shipping_by' => 'by_weight', 'default_shipping_cost' => 5.00,
            'ranges' => json_encode([['from' => 0, 'up_to' => 10, 'cost' => 2.00]]),
            'handling_fee_amount' => 1.50, 'handling_fee_amount_type' => 'fixed',
        ]));
        $this->shopperToken(); // the customer's account
        // Placed orders are numbered from the store settings.
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = $this->staffToken();
        $shipping = [
            'methodId' => 46, 'serviceType' => 'flat_rate_weight',
            'destination' => ['countryCode' => 'US', 'state' => 'CA', 'city' => 'Los Angeles', 'postalCode' => '90001'],
        ];
        $order = $shipping + [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.900000'],
            'coupon' => null,
            'products' => [['product_id' => self::LAMP, 'quantity' => 1]],
        ];
        $billing = [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
        ];

        foreach (['existing-customer', 'new-customer'] as $endpoint) {
            $calculated = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order + ['manualDiscount' => 10], $token);
            $this->assertSame(200, $calculated->status(), $calculated->getContent());
            // EUR: 68.05 + shipping 3.15 (3.50 USD, handling once) - manual 10.00 (order currency).
            $this->assertEquals(3.15, $calculated->json('data.shippingCost'), $endpoint);
            $this->assertSame(6120, $calculated->json('data.amount'), $endpoint);

            $body = $order + [
                'sessionToken' => $calculated->json('data.sessionToken'),
                'paymentMethod' => ['method' => 'manual_payment', 'emailInvoice' => false],
                'billingInformation' => $billing,
            ] + ($endpoint === 'existing-customer'
                ? ['customerId' => $this->customerId]
                : ['email' => 'grace@example.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
                    'firstName' => 'Grace', 'lastName' => 'Hopper']);

            // A wrong amount is still refused (the server recalculates).
            $wrong = $this->dashboard('POST', "/api/dashboard/orders/{$endpoint}", $body + ['amount' => 6120 - 315], $token);
            $this->assertSame(422, $wrong->status(), $wrong->getContent());
            $this->assertSame('Amount mismatch. Order cannot be placed.', $wrong->json('message'));
            $this->assertSame(6120, $wrong->json('calculated'), $endpoint);

            $placed = $this->dashboard('POST', "/api/dashboard/orders/{$endpoint}", $body + ['amount' => 6120], $token);
            $this->assertSame(200, $placed->status(), $placed->getContent());
            $row = DB::table('orders')->where('is_draft', 0)->orderByDesc('id')->first();
            $this->assertEquals(61.20, (float) $row->total_amount, $endpoint);
            $this->assertEquals(3.15, (float) $row->shipping_cost, $endpoint);
            $this->assertEquals(10.00, (float) $row->manual_discount, $endpoint);
            $this->assertSame('EUR', $row->currency_code);
        }
    }

    /**
     * The reported case: snake_case shipping keys, a manual discount session
     * larger than the merchandise, an offline method. The zone also has a
     * FedEx method whose rates cannot be converted (an account currency the
     * store does not have): quoting every method fails, quoting the selected
     * one does not. Order creation quotes the selected method as
     * order-calculate does, so both endpoints accept its amount.
     */
    public function test_dashboard_orders_accept_the_order_calculate_amount_when_another_method_cannot_be_quoted(): void
    {
        $this->fedexCurrency = 'CAD'; // not a store currency: conversion fails
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['bank_deposit' => 'Bank deposit', 'cash_on_delivery' => 'Cash on delivery'] as $code => $name) {
            DB::table('store_payment_methods')->insert([
                'store_id' => self::STORE_ID, 'method_code' => $code, 'category' => 'offline', 'display_name' => $name,
                'is_enabled' => true, 'is_configured' => true, 'available_currencies' => json_encode(['*']),
                'configuration' => json_encode(['account_information' => 'Bank 1', 'delivery_information' => 'Pay the courier.']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->shopperToken(); // the customer's account
        $token = $this->staffToken();
        $order = [
            'isDraft' => false,
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => '1.000000'],
            'method_id' => self::FLAT, 'service_type' => 'flat_rate',
            'destination' => ['country_code' => 'US', 'state' => 'TX', 'city' => 'test', 'postal_code' => '78232'],
            'coupon' => null,
            'products' => [['product_id' => self::LAMP, 'quantity' => 1]],
        ];
        $billing = [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'San Antonio', 'state' => 'TX', 'zip' => '78232', 'country' => 'US',
        ];

        foreach (['existing-customer' => 'bank_deposit', 'new-customer' => 'cash_on_delivery'] as $endpoint => $method) {
            $calculated = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order + ['manualDiscount' => 250], $token);
            $this->assertSame(200, $calculated->status(), $calculated->getContent());
            // 75.61 + shipping 12.50 - manual 250 capped to the merchandise (75.61).
            $this->assertSame(1250, $calculated->json('data.amount'), $endpoint);

            $body = $order + [
                'manualDiscount' => 250,
                'sessionToken' => $calculated->json('data.sessionToken'),
                'paymentMethod' => ['method' => $method, 'description' => '', 'emailInvoice' => true],
                'billingInformation' => $billing,
            ] + ($endpoint === 'existing-customer'
                ? ['customerId' => $this->customerId]
                : ['email' => 'grace@example.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
                    'firstName' => 'Grace', 'lastName' => 'Hopper']);

            $wrong = $this->dashboard('POST', "/api/dashboard/orders/{$endpoint}", $body + ['amount' => 2500], $token);
            $this->assertSame(422, $wrong->status(), $wrong->getContent());
            $this->assertSame('Amount mismatch. Order cannot be placed.', $wrong->json('message'));
            $this->assertSame(1250, $wrong->json('calculated'), $endpoint);

            $placed = $this->dashboard('POST', "/api/dashboard/orders/{$endpoint}", $body + ['amount' => 1250], $token);
            $this->assertSame(200, $placed->status(), $placed->getContent());
            $row = DB::table('orders')->where('is_draft', 0)->orderByDesc('id')->first();
            $this->assertEquals(12.50, (float) $row->total_amount, $endpoint);
            $this->assertEquals(12.50, (float) $row->shipping_cost, $endpoint);
            // Offline methods (bank deposit, cash on delivery) await payment: only manual_payment awaits fulfillment.
            $this->assertSame('Awaiting Payment', $row->status, $endpoint);
        }
    }

    /**
     * Dashboard get-shipping-rates with the order's products quotes the
     * server-side package of the storefront and order-calculate (product
     * shipping rules included), so it returns the rate order-calculate
     * charges.
     */
    public function test_dashboard_shipping_rates_from_products_match_order_calculate(): void
    {
        // A fixed product shipping cost: only a server-side package applies it.
        DB::table('products')->where('id', $this->mug)->update(['fixed_shipping_cost' => 3.00]);
        $zone = (int) DB::table('shipping_methods')->where('id', self::FLAT)->value('shipping_zone_id');
        DB::table('shipping_zones')->where('id', $zone)->update(['handling_fee_type' => 'per_method']);
        DB::table('shipping_methods')->insert($this->method(46, $zone, 'flat_rate_weight', 'Freight', [
            'charge_shipping_by' => 'by_weight', 'default_shipping_cost' => 5.00,
            'ranges' => json_encode([['from' => 0, 'up_to' => 2, 'cost' => 2.00], ['from' => 2, 'up_to' => 10, 'cost' => 4.00]]),
            'handling_fee_amount' => 10, 'handling_fee_amount_type' => 'percentage',
        ]));
        $token = $this->staffToken();
        $products = [['product_id' => self::LAMP, 'quantity' => 1], ['product_id' => $this->mug, 'quantity' => 1]];

        $rates = $this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', [
            'destination' => self::US, 'currency' => 'EUR', 'products' => $products,
        ], $token);
        $this->assertSame(200, $rates->status(), $rates->getContent());
        $byMethod = collect($rates->json('data.rates.rates'))->keyBy('method_id');
        // Established response shape kept (snake_case keys with aliases).
        $this->assertSame($byMethod[self::FLAT]['total_charge'], $byMethod[self::FLAT]['totalCharge']);

        foreach ([self::FLAT => 'flat_rate', 46 => 'flat_rate_weight'] as $methodId => $serviceType) {
            $calculated = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', [
                'isMultiAddress' => false, 'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.900000'], 'coupon' => null,
                'method_id' => $methodId, 'service_type' => $serviceType, 'destination' => self::US, 'products' => $products,
                'manualDiscount' => 0,
            ], $token);
            $this->assertSame(200, $calculated->status(), $calculated->getContent());
            $this->assertEquals($calculated->json('data.matchedRate.totalCharge'), $byMethod[$methodId]['total_charge'], "method {$methodId}");
        }
        // Flat 12.50 + fixed 3.00 = 15.50 USD = 13.95 EUR.
        $this->assertEquals(13.95, $byMethod[self::FLAT]['total_charge']);
        // The fixed-cost mug is not weighed: weight 1 -> range 0 – 2 = 2.00
        // (the default 5.00 only when no range matches), handling 10% = 0.20,
        // fixed 3.00: 5.20 USD = 4.68 EUR, the fee once (0.18 EUR).
        $this->assertEquals(4.68, $byMethod[46]['total_charge']);
        $this->assertEquals(0.18, $byMethod[46]['handlingFee']);
    }

    /**
     * Dashboard "Custom" shipping: the staff cost is the shipping, once, and
     * no configured method is quoted; "None": no shipping. The storefront
     * endpoint ignores both.
     */
    public function test_dashboard_custom_and_none_shipping_are_calculated_without_a_configured_method(): void
    {
        $token = $this->staffToken();
        $custom = ['method' => 'custom', 'name' => 'Courier', 'cost' => 250];

        $response = $this->dashboardCalculate(['manualDiscount' => 0, 'shippingMethod' => $custom], $token);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertEquals(250, $response->json('data.shippingCost'));
        $this->assertSame(32561, $response->json('data.amount'), 'Lamp 75.61 + custom shipping 250.');
        $this->assertNull($response->json('data.matchedRate'));

        $none = $this->dashboardCalculate(['manualDiscount' => 0, 'shippingMethod' => ['method' => 'none']], $token);
        $this->assertSame(200, $none->status(), $none->getContent());
        $this->assertEquals(0, $none->json('data.shippingCost'));
        $this->assertSame(7561, $none->json('data.amount'));

        $invalid = $this->dashboardCalculate(['manualDiscount' => 0, 'shippingMethod' => ['method' => 'custom']], $token);
        $this->assertSame(422, $invalid->status(), $invalid->getContent());

        // The configured method is still quoted without a custom option, and
        // the storefront never applies one.
        $this->assertEquals(12.5, $this->dashboardCalculate(['manualDiscount' => 0], $token)->json('data.shippingCost'));
        $storefront = $this->calculate(['shippingMethod' => $custom]);
        $storefront->assertOk();
        $this->assertSame(8811, $storefront->json('data.amount'));
    }

    /**
     * Dashboard and storefront get-shipping-rates for the same cart: the
     * same rates (FedEx included), and the measured cost of each call
     * (tenant queries, FedEx requests).
     */
    public function test_dashboard_and_storefront_rates_are_identical_and_measured(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 10:00:00'));
        DB::table('products')->where('id', $this->mug)->update(['fixed_shipping_cost' => 3.00]);
        $token = $this->staffToken();
        $destination = ['country_code' => 'US', 'state' => 'CA', 'city' => 'Bakersfield', 'postal_code' => '93313'];
        $products = [['product_id' => self::LAMP, 'quantity' => 1], ['product_id' => $this->mug, 'quantity' => 1]];
        foreach ($products as $line) {
            DB::table('carts')->insert(['store_id' => self::STORE_ID, 'session_id' => 'measure-guest', 'product_id' => $line['product_id'],
                'quantity' => $line['quantity'], 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        $measure = function (callable $call): array {
            $queries = 0;
            $sql = [];
            $listener = function ($query) use (&$queries, &$sql) { $queries++; $sql[] = $query->sql; };
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\QueryExecuted::class, $listener);
            $fedexBefore = count(Http::recorded(fn ($request) => str_contains($request->url(), '/rate/')));
            $started = microtime(true);
            $response = $call();
            $ms = (int) round((microtime(true) - $started) * 1000);
            \Illuminate\Support\Facades\Event::forget(\Illuminate\Database\Events\QueryExecuted::class);

            return [$response->assertOk()->json(), $queries, count(Http::recorded(fn ($request) => str_contains($request->url(), '/rate/'))) - $fedexBefore, $ms, $sql];
        };
        $dashboard = fn () => $this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', ['destination' => $destination, 'currency' => 'USD', 'products' => $products], $token);
        $storefront = function () use ($destination) {
            $this->app['auth']->forgetGuards();

            return $this->postJson('/api/web/checkout/get-shipping-rates', ['destination' => $destination, 'currency' => 'USD'],
                ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'measure-guest']);
        };

        $results = [
            'dashboard' => $measure($dashboard),
            'storefront' => $measure($storefront),
            'dashboardAgain' => $measure($dashboard),
            'storefrontAgain' => $measure($storefront),
        ];
        if ($dump = getenv('NTS_DUMP_SHIPPING')) {
            file_put_contents($dump, json_encode(array_map(fn ($r) => ['queries' => $r[1], 'fedexRequests' => $r[2], 'ms' => $r[3], 'sql' => $r[4], 'body' => $r[0]], $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        $rates = fn (array $body) => array_map(fn ($rate) => [$rate['method_id'], $rate['service_type'], (float) $rate['total_charge']], $body['data']['rates']['rates']);
        $this->assertSame($rates($results['storefront'][0]), $rates($results['dashboard'][0]));
        $this->assertContains([self::FEDEX, 'FEDEX_2_DAY', 25.0], $rates($results['dashboard'][0]), 'FedEx 22.00 + fixed 3.00');
        $this->assertSame($results['dashboard'][0], $results['dashboardAgain'][0]);
        $this->assertSame($results['storefront'][0], $results['storefrontAgain'][0]);
    }

    /**
     * FedEx answering 503 for every service: both endpoints still return
     * the zone's other methods, never a FedEx rate; a failure is not kept,
     * so the next quote asks FedEx again and lists its rates.
     */
    public function test_fedex_503_keeps_the_other_methods_and_is_not_cached(): void
    {
        $token = $this->staffToken();
        $destination = ['country_code' => 'US', 'state' => 'CA', 'city' => 'Bakersfield', 'postal_code' => '93313'];
        $body = ['destination' => $destination, 'currency' => 'USD', 'products' => [['product_id' => self::LAMP, 'quantity' => 1]]];
        DB::table('carts')->insert(['store_id' => self::STORE_ID, 'session_id' => 'down-guest', 'product_id' => self::LAMP,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $methods = fn ($response) => array_values(array_unique(array_column($response->assertOk()->json('data.rates.rates'), 'method_id')));

        $this->fedexDown = true;
        $down = $this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', $body, $token);
        $this->app['auth']->forgetGuards();
        $storefrontDown = $this->postJson('/api/web/checkout/get-shipping-rates', ['destination' => $destination, 'currency' => 'USD'],
            ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'down-guest']);
        $this->assertSame([self::FLAT], $methods($down), 'Flat rate stays; FedEx is unavailable (free shipping needs 80).');
        $this->assertSame([self::FLAT], $methods($storefrontDown));

        $this->fedexDown = false;
        $up = $this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', $body, $token);
        $this->assertSame([self::FLAT, self::FEDEX], $methods($up));
        $this->assertEqualsCanonicalizing(['FEDEX_GROUND', 'FEDEX_2_DAY', 'STANDARD_OVERNIGHT'],
            array_column(array_filter($up->json('data.rates.rates'), fn ($rate) => $rate['method_id'] === self::FEDEX), 'service_type'));
    }

    /**
     * FedEx currency: a USD-only FedEx account and a GBP order. FedEx's
     * CURRENCY.TYPE.INVALID answer names USD; the quote is repeated once in
     * USD (declared / customs values too) and the USD rates are converted
     * once to GBP with the store's rates (GBP 0.80 per USD). Later quotes
     * ask in USD directly. US -> US (domestic) and US -> GB (international,
     * customs) both; a USD order is unchanged; an account currency the store
     * cannot convert lists no FedEx rate; other FedEx errors are not retried.
     */
    public function test_fedex_quotes_in_the_account_currency_and_converts_once(): void
    {
        $gbp = $this->currency('GBP', 0.8, 2);
        DB::table('shipping_zones')->update(['countries' => json_encode(['US', 'GB'])]);
        FedexConfiguration::query()->update(['enabled_services' => json_encode(['FEDEX_GROUND', 'FEDEX_2_DAY', 'STANDARD_OVERNIGHT', 'INTERNATIONAL_ECONOMY'])]);
        DB::table('products')->where('id', self::LAMP)->update(['country_of_origin' => 'US', 'commodity_description' => 'Desk lamp']);
        $this->fedexAccountCurrencies = ['USD'];
        $service = app(\App\Services\FedEx\ShippingRateService::class);
        $package = fn (int $quantity) => app(\App\Services\Shipping\ShippingPackageBuilder::class)->build(self::STORE_ID, [['product_id' => self::LAMP, 'quantity' => $quantity]]);
        $requests = fn () => collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/rate/'))->values();
        $fedex = fn (array $result) => collect($result['rates'] ?? [])->where('method_id', self::FEDEX)
            ->mapWithKeys(fn ($rate) => [$rate['service_type'] => [$rate['currency'], $rate['total_charge']]])->all();
        $log = [];

        // 1. US -> US, GBP order: rejected in GBP, quoted in USD, shown in GBP.
        $before = $requests()->count();
        $domesticGbp = $service->getCheckoutShippingRates(self::US, $package(1), self::STORE_ID, null, 'GBP');
        $sent = $requests()->slice($before);
        $this->assertSame(['GBP', 'GBP', 'GBP', 'USD', 'USD', 'USD'], $sent->map(fn ($pair) => $pair[0]['requestedShipment']['preferredCurrency'])->all());
        $this->assertSame(['FEDEX_GROUND' => ['GBP', 12.0], 'FEDEX_2_DAY' => ['GBP', 17.6], 'STANDARD_OVERNIGHT' => ['GBP', 32.0]], $fedex($domesticGbp));
        $this->assertArrayNotHasKey('customsClearanceDetail', $sent->last()[0]['requestedShipment'], 'Domestic: no customs.');
        $log['US->US GBP'] = ['sent' => 'GBP then USD', 'returned' => 'USD', 'rate' => 0.8, 'FEDEX_2_DAY' => '22.00 USD -> 17.60 GBP'];

        // Learned: the next quote (another package, so no cached rate) asks in USD at once.
        $before = $requests()->count();
        $service->getCheckoutShippingRates(self::US, $package(2), self::STORE_ID, null, 'GBP');
        $this->assertSame(['USD', 'USD', 'USD'], $requests()->slice($before)->map(fn ($pair) => $pair[0]['requestedShipment']['preferredCurrency'])->values()->all());

        // 2. US -> US, USD order: one quote, unchanged amounts.
        $before = $requests()->count();
        $domesticUsd = $service->getCheckoutShippingRates(self::US, $package(3), self::STORE_ID, null, 'USD');
        $this->assertSame(3, $requests()->count() - $before);
        $this->assertSame(['USD', 22.0], $fedex($domesticUsd)['FEDEX_2_DAY']);

        // 3. US -> GB, GBP order: international, customs values in USD too.
        $uk = ['country_code' => 'GB', 'state' => null, 'city' => 'London', 'postal_code' => 'SW1A 1AA'];
        Cache::flush();
        $before = $requests()->count();
        $intlGbp = $service->getCheckoutShippingRates($uk, $package(1), self::STORE_ID, null, 'GBP');
        $sent = $requests()->slice($before)->values();
        $this->assertSame(['INTERNATIONAL_ECONOMY', 'INTERNATIONAL_ECONOMY'], $sent->map(fn ($pair) => $pair[0]['requestedShipment']['serviceType'])->all());
        $this->assertSame('UKL', $sent[0][0]['requestedShipment']['customsClearanceDetail']['commodities'][0]['customsValue']['currency']);
        $this->assertSame('USD', $sent[1][0]['requestedShipment']['customsClearanceDetail']['commodities'][0]['customsValue']['currency']);
        $this->assertSame(75.61, $sent[1][0]['requestedShipment']['customsClearanceDetail']['commodities'][0]['customsValue']['amount']);
        $this->assertSame(['INTERNATIONAL_ECONOMY' => ['GBP', 44.0]], $fedex($intlGbp));

        // 4. US -> GB, USD order.
        $intlUsd = $service->getCheckoutShippingRates($uk, $package(2), self::STORE_ID, null, 'USD');
        $this->assertSame(['INTERNATIONAL_ECONOMY' => ['USD', 55.0]], $fedex($intlUsd));

        // 5. The account accepts only a currency the store has no rate for:
        // no FedEx rate (never another currency guessed), the flat rate stays.
        Cache::flush();
        $this->fedexAccountCurrencies = ['CAD'];
        $before = $requests()->count();
        $unsupported = $service->getCheckoutShippingRates(self::US, $package(1), self::STORE_ID, null, 'GBP');
        $this->assertSame([], $fedex($unsupported));
        $this->assertContains(self::FLAT, array_column($unsupported['rates'], 'method_id'));
        $this->assertSame(3, $requests()->count() - $before, 'Not retried: no convertible allowed currency.');

        // 6. Services failing for other reasons: only the currency is retried;
        // the other errors stay errors, the other services are returned.
        Cache::flush();
        $this->fedexAccountCurrencies = ['USD'];
        $this->failingService = 'FEDEX_GROUND';
        $mixed = $service->getCheckoutShippingRates(self::US, $package(1), self::STORE_ID, null, 'GBP');
        $this->assertSame(['FEDEX_2_DAY' => ['GBP', 17.6], 'STANDARD_OVERNIGHT' => ['GBP', 32.0]], $fedex($mixed));
        $this->fedexAccountCurrencies = null;
        $before = $requests()->count();
        $service->getCheckoutShippingRates(self::US, $package(4), self::STORE_ID, null, 'USD');
        $this->assertSame(3, $requests()->count() - $before, 'A non-currency error is never retried.');

        // Dashboard and storefront endpoints: the same GBP rates.
        Cache::flush();
        $this->failingService = null;
        $this->fedexAccountCurrencies = ['USD'];
        DB::table('carts')->insert(['store_id' => self::STORE_ID, 'session_id' => 'gbp-guest', 'product_id' => self::LAMP,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $dashboard = $this->dashboard('POST', '/api/dashboard/checkout/get-shipping-rates', ['destination' => self::US, 'currency' => 'GBP', 'products' => [['product_id' => self::LAMP, 'quantity' => 1]]], $this->staffToken())->assertOk();
        $this->app['auth']->forgetGuards();
        $storefront = $this->postJson('/api/web/checkout/get-shipping-rates', ['destination' => self::US, 'currency' => 'GBP'], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'gbp-guest'])->assertOk();
        $this->assertSame($storefront->json('data.rates.rates'), $dashboard->json('data.rates.rates'));
        $this->assertSame(17.6, collect($dashboard->json('data.rates.rates'))->firstWhere('service_type', 'FEDEX_2_DAY')['total_charge']);

        if ($dump = getenv('NTS_DUMP_FEDEX_CURRENCY')) {
            file_put_contents($dump, json_encode($log + ['US->US USD' => $fedex($domesticUsd), 'US->GB GBP' => $fedex($intlGbp), 'US->GB USD' => $fedex($intlUsd)], JSON_PRETTY_PRINT));
        }
        $this->assertNotNull($gbp);
    }

    /**
     * Shipping handling fees are saved with the order and returned by the
     * order APIs: for every zone setting (none, one zone fee, per-method
     * fee; percentage and fixed; shown separately or not), order-calculate
     * charges the rate's total once, both dashboard order endpoints and
     * storefront place-order save it, and the order returns shippingCost =
     * shippingCharge + handlingFee. Updates and historical orders never
     * invent or duplicate a fee.
     */
    public function test_handling_fees_are_saved_with_orders_and_returned_once(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline', 'display_name' => 'Cash on delivery',
            'is_enabled' => true, 'is_configured' => true, 'available_currencies' => json_encode(['*']),
            'configuration' => json_encode(['delivery_information' => 'Pay the courier.']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->shopperToken(); // the existing customer's account
        $token = $this->staffToken();
        $order = [
            'isMultiAddress' => false, 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => '1.000000'], 'coupon' => null,
            'method_id' => self::FLAT, 'service_type' => 'flat_rate', 'destination' => self::US,
            'products' => [['product_id' => self::LAMP, 'quantity' => 1]], 'manualDiscount' => 0,
        ];
        $billing = ['firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test', 'addressLine1' => '1 Main Street', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US'];
        $detail = fn (int $id) => json_decode((new \App\Http\Resources\OrderResource(\App\Models\Order::with('billingInformation')->findOrFail($id)))->toJson(), true);
        $split = fn (array $data) => [(float) $data['shippingCost'], $data['shippingCharge'], $data['handlingFee'], $data['showHandlingFeeSeparately']];

        // [zone type, zone amount, zone amount type, method amount, method amount type, shown separately] => fee on the 12.50 flat rate
        $cases = [
            'no fee'                  => [['none', null, null, null, null, true], 0.0],
            'zone 10% shown'          => [['single', 10, 'percentage', null, null, true], 1.25],
            'zone fixed 2.00 shown'   => [['single', 2, 'fixed', null, null, true], 2.0],
            'method 10% shown'        => [['per_method', null, null, 10, 'percentage', true], 1.25],
            'method fixed 3.00 shown' => [['per_method', null, null, 3, 'fixed', true], 3.0],
            'zone 10% combined'       => [['single', 10, 'percentage', null, null, false], 1.25],
        ];
        $endpointIndex = 0;
        foreach ($cases as $label => [[$type, $zoneAmount, $zoneAmountType, $methodAmount, $methodAmountType, $shown], $fee]) {
            DB::table('shipping_zones')->update(['handling_fee_type' => $type, 'handling_fee_amount' => $zoneAmount,
                'handling_fee_amount_type' => $zoneAmountType, 'show_handling_fee_separately' => $shown]);
            DB::table('shipping_methods')->where('id', self::FLAT)->update(['handling_fee_amount' => $methodAmount, 'handling_fee_amount_type' => $methodAmountType]);
            $total = round(12.50 + $fee, 2);
            $showsFee = $shown && $fee > 0;

            // The rate list and order-calculate: the fee once in the shipping total.
            $calculated = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order, $token);
            $this->assertSame(200, $calculated->status(), "{$label}: " . $calculated->getContent());
            $this->assertEquals($total, $calculated->json('data.shippingCost'), $label);
            $this->assertEquals($fee, $calculated->json('data.matchedRate.handlingFee') + ($shown ? 0 : 0), $label);
            $this->assertSame((int) round((75.61 + $total) * 100), $calculated->json('data.amount'), "{$label}: products + shipping incl. fee, once");

            // Placed by each order endpoint in turn, then read back.
            $endpoint = ['existing-customer', 'new-customer', 'storefront'][$endpointIndex++ % 3];
            if ($endpoint === 'storefront') {
                $this->app['auth']->forgetGuards();
                $this->postJson('/api/web/orders/place-order', $order + $billing + [
                    'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery', 'isMultiAddress' => false,
                    'amount' => $calculated->json('data.amount'), 'shippingCost' => 0,
                ], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'fee-guest-' . $endpointIndex, 'Idempotency-Key' => 'fee-' . $endpointIndex])->assertOk();
            } else {
                $session = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order, $token);
                $placed = $this->dashboard('POST', "/api/dashboard/orders/{$endpoint}", $order + [
                    'sessionToken' => $session->json('data.sessionToken'), 'amount' => $session->json('data.amount'),
                    'paymentMethod' => ['method' => 'manual_payment', 'emailInvoice' => false], 'billingInformation' => $billing,
                ] + ($endpoint === 'existing-customer'
                    ? ['customerId' => $this->customerId]
                    : ['email' => "fee{$endpointIndex}@example.test", 'password' => 'secret123', 'password_confirmation' => 'secret123', 'firstName' => 'Grace', 'lastName' => 'Hopper']), $token);
                $this->assertSame(200, $placed->status(), "{$label} {$endpoint}: " . $placed->getContent());
                $response = $endpoint === 'existing-customer' ? $placed->json('data') : $placed->json('data.0');
                $this->assertEquals([$total, round(12.50, 6), $fee, $showsFee], $split($response), "{$label} {$endpoint} response");
            }
            $row = DB::table('orders')->where('is_draft', 0)->orderByDesc('id')->first();
            $this->assertEquals($total, (float) $row->shipping_cost, "{$label} {$endpoint}");
            $this->assertEquals(round(75.61 + $total, 2), (float) $row->total_amount, "{$label} {$endpoint}: total counts the fee once");
            $this->assertEquals([$total, 12.5, $fee, $showsFee], $split($detail((int) $row->id)), "{$label} {$endpoint} detail");
        }

        // Re-reading changes nothing; an edited shipping amount shows no stale fee.
        $orderId = (int) DB::table('orders')->where('is_draft', 0)->orderByDesc('id')->value('id');
        $this->assertSame($detail($orderId)['handlingFee'], $detail($orderId)['handlingFee']);
        DB::table('orders')->where('id', $orderId)->update(['shipping_cost' => 20]);
        $this->assertEquals([20.0, 20.0, 0.0, false], $split($detail($orderId)));

        // A historical order without a saved rate: no fee invented, totals unchanged.
        DB::table('billing_information')->where('id', DB::table('orders')->where('id', $orderId)->value('billing_information_id'))->update(['shipping_data' => null]);
        DB::table('orders')->where('id', $orderId)->update(['shipping_cost' => 13.75]);
        $this->assertEquals([13.75, 13.75, 0.0, false], $split($detail($orderId)));
    }

    /**
     * The saved shipping split (shippingCharge + handlingFee = shippingCost)
     * on every order response, in emails and the invoice, at the order
     * currency's configured precision; the fee is never added twice.
     */
    public function test_shipping_split_is_returned_everywhere_and_formatted_with_the_currency_precision(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipping_zones')->update(['handling_fee_type' => 'single', 'handling_fee_amount' => 10,
            'handling_fee_amount_type' => 'percentage', 'show_handling_fee_separately' => true]);
        $shopper = $this->shopperToken();
        $token = $this->staffToken();
        $order = [
            'isMultiAddress' => false, 'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => '1.000000'], 'coupon' => null,
            'method_id' => self::FLAT, 'service_type' => 'flat_rate', 'destination' => self::US,
            'products' => [['product_id' => self::LAMP, 'quantity' => 1]], 'manualDiscount' => 0,
        ];
        $session = $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $order, $token);
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $order + [
            'customerId' => $this->customerId, 'sessionToken' => $session->json('data.sessionToken'), 'amount' => $session->json('data.amount'),
            'paymentMethod' => ['method' => 'manual_payment', 'emailInvoice' => false],
            'billingInformation' => ['firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test', 'addressLine1' => '1 Main Street', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US'],
        ], $token)->assertOk();
        $placed = \App\Models\Order::with('billingInformation')->where('is_draft', 0)->latest('id')->firstOrFail();
        $this->assertEquals(89.36, (float) $placed->total_amount, '75.61 + 12.50 + 1.25 handling, once');
        // Another store's order of the same shopper id never appears.
        DB::table('orders')->insert(['store_id' => self::OTHER_STORE_ID, 'user_id' => $this->shopper->id, 'order_number' => '9001', 'is_draft' => 0,
            'status' => 'Completed', 'total_amount' => 5, 'shipping_cost' => 5, 'currency_code' => 'USD', 'created_at' => now(), 'updated_at' => now()]);

        $web = function (string $uri) use ($shopper) {
            $this->app['auth']->forgetGuards();

            return $this->getJson($uri, ['X-Store-Hash' => self::STORE_HASH, 'Authorization' => 'Bearer ' . $shopper])->assertOk();
        };
        $split = fn (array $data) => array_intersect_key($data, array_flip(['shippingCost', 'shippingCharge', 'handlingFee', 'showHandlingFeeSeparately']));
        $expected = ['shippingCost' => '13.75', 'shippingCharge' => 12.5, 'handlingFee' => 1.25, 'showHandlingFeeSeparately' => true];

        // 1-3. Storefront order detail, both "my orders" lists, order resources.
        $detail = $web('/api/web/orders/order-detail?orderId=' . $placed->order_number)->json('data');
        $this->assertSame($expected, $split($detail));
        $this->assertSame('89.36', $detail['totalAmount']);
        $myOrders = $web('/api/web/customers/my-orders?isDraft=false')->json('orders');
        $this->assertCount(1, $myOrders, 'Only this store\'s orders.');
        $this->assertSame($expected, $split($myOrders[0]));
        $this->assertSame('89.36', $myOrders[0]['totalAmount']);
        $storefrontList = $web('/api/web/orders/my-orders')->json('data');
        $this->assertSame($expected, $split($storefrontList[0]));
        $resource = json_decode((new \App\Http\Resources\OrderResource($placed))->toJson(), true);
        $wanted = $expected + ['totalAmount' => '89.36', 'shippingCostAfterDiscount' => '13.75'];
        $got = array_intersect_key($resource, $wanted);
        ksort($wanted);
        ksort($got);
        $this->assertSame($wanted, $got);

        // 4. Emails (default template) and the invoice: separate lines that add up to the total.
        $email = fn () => app(\App\Services\TransactionalEmailService::class)->renderDefault('order_email',
            \App\Services\TransactionalEmailContext::withLegacyAliases(['order' => \App\Services\TransactionalEmailContext::order(\App\Models\Order::with('billingInformation', 'items.product')->findOrFail($placed->id))]))['html'];
        $html = $email();
        $this->assertStringContainsString('Handling fee:', $html);
        $this->assertStringContainsString('12.50', $html);
        $this->assertStringContainsString('1.25', $html);
        $this->assertStringContainsString('89.36', $html);
        $this->assertStringNotContainsString('13.75', $html, 'Not also the combined line.');
        $invoice = view('pdf.invoice', ['orders' => collect([$placed]), 'order' => $placed, 'logoBase64' => null, 'store' => null])->render();
        $this->assertStringContainsString('Handling Fee:', $invoice);
        $blade = (new \App\Mail\OrderPlacedMail($placed, $placed->customer, self::STORE_ID))->render();
        $this->assertStringContainsString('Handling fee:', $blade);

        // 5. Shown combined: one shipping line, no fee line; the API still reports the fee.
        $snapshot = $placed->billingInformation->shipping_data;
        DB::table('billing_information')->where('id', $placed->billing_information_id)->update(['shipping_data' => json_encode(['show_handling_fee_separately' => false] + $snapshot)]);
        $html = $email();
        $this->assertStringNotContainsString('Handling fee:', $html);
        $this->assertStringContainsString('13.75', $html);
        $combined = $web('/api/web/orders/order-detail?orderId=' . $placed->order_number)->json('data');
        $this->assertFalse($combined['showHandlingFeeSeparately']);
        $this->assertSame(1.25, $combined['handlingFee']);

        // 7. Precision follows the store's currency settings: USD with 3 decimals, and 0 (JPY-like).
        // A settings change applies from the next request (per-request lookup).
        DB::table('currencies')->where('id', $this->usd)->update(['decimal_places' => 3]);
        $this->app->forgetScopedInstances();
        $three = $web('/api/web/orders/order-detail?orderId=' . $placed->order_number)->json('data');
        $this->assertSame(['shippingCost' => '13.750', 'shippingCharge' => 12.5, 'handlingFee' => 1.25], array_intersect_key($three, array_flip(['shippingCost', 'shippingCharge', 'handlingFee'])));
        $this->assertSame('89.360', $three['totalAmount']);
        DB::table('currencies')->where('id', $this->usd)->update(['decimal_places' => 0]);
        $this->app->forgetScopedInstances();
        $zero = $web('/api/web/customers/my-orders?isDraft=false')->json('orders.0');
        // 14 = 13 + 1: the parts add up to the shown total at that precision.
        // (JSON writes the numbers 13.0 / 1.0 as 13 / 1.)
        $this->assertSame(['shippingCost' => '14', 'shippingCharge' => 13, 'handlingFee' => 1, 'showHandlingFeeSeparately' => false], $split($zero));
        $this->assertSame('89', $zero['totalAmount']);
        $this->assertSame(89.36, (float) DB::table('orders')->where('id', $placed->id)->value('total_amount'), 'Stored amounts are never rounded.');
    }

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
        return $this->tokenFor($this->staff);
    }

    /** A dashboard login token, as the dashboard login issues it. */
    private function tokenFor(CentralUser $user): string
    {
        return $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;
    }

    /** The dashboard order-calculate endpoint (its own route and middleware). */
    private function dashboardCalculate(array $extra, ?string $token)
    {
        return $this->dashboard('POST', '/api/dashboard/orders/order-calculate', $this->payload($extra), $token);
    }

    /** Starts a session (manualDiscount without sessionToken): its token. */
    private function startDiscountSession(float $amount, string $token, array $extra = []): string
    {
        $response = $this->dashboardCalculate(['manualDiscount' => $amount] + $extra, $token);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data.sessionToken');
    }

    private function sessionRow(string $sessionToken): ?object
    {
        return DB::table('pending_manual_discounts')->where('token_hash', hash('sha256', $sessionToken))->first();
    }

    private function latestDraft(): object
    {
        return DB::table('orders')->where('is_draft', 1)->where('id', '!=', $this->draft)->orderByDesc('id')->first();
    }

    /** A storefront shopper's (tenant) login token: the draft's customer. */
    private function shopperToken(): string
    {
        if (!$this->shopper) {
            $userId = DB::table('users')->insertGetId([
                'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace',
                'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->shopper = User::on('tenant')->findOrFail($userId);
        }

        return $this->shopper->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;
    }

    /** A dashboard API request with an optional Bearer token. */
    private function dashboard(string $method, string $uri, array $body, ?string $token)
    {
        $this->app['auth']->forgetGuards();
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'Idempotency-Key' => 'dashboard-' . uniqid()];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $this->json($method, $uri, $body, $headers);
    }

    /**
     * A dashboard draft (no payment) of one lamp, shipped by the flat rate:
     * the same order as calculate()'s default, with its amount after the
     * saved 10.00 discount (75.61 + 12.50 - 10.00).
     */
    private function draftPayload(array $overrides): array
    {
        return array_replace([
            'isDraft' => true,
            'amount' => 7811,
            'selectedCurrency' => ['id' => $this->usd, 'exchangeRate' => 1],
            'method_id' => self::FLAT,
            'service_type' => 'flat_rate',
            'destination' => self::US,
            'products' => [['product_id' => self::LAMP, 'quantity' => 1]],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Main Street', 'city' => 'Los Angeles', 'state' => 'CA', 'zip' => '90001', 'country' => 'US',
            ],
        ], $overrides);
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

    private function coupon(string $code, string $type, float $amount, ?string $currencyCode = null): array
    {
        $id = DB::table('coupon_code')->insertGetId([
            'store_id' => self::STORE_ID, 'couponCode' => $code, 'discountType' => $type,
            'discountAmount' => $amount, 'currencyCode' => $currencyCode, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'couponCode' => $code];
    }

    /** FedEx sandbox stand-in: OAuth token and one rate per requested service. */
    private function fakeFedex(): void
    {
        $charges = ['FEDEX_GROUND' => 15.0, 'FEDEX_2_DAY' => 22.0, 'STANDARD_OVERNIGHT' => 40.0, 'INTERNATIONAL_ECONOMY' => 55.0];
        Http::fake([
            'fedex.test/oauth/token' => Http::response(['access_token' => 'token', 'expires_in' => 3600]),
            'fedex.test/rate/*' => function (HttpRequest $request) use ($charges) {
                $service = $request['requestedShipment']['serviceType'] ?? '';
                // An account that accepts only some currencies rejects any
                // other preferred, declared or customs value currency, as
                // FedEx does (CURRENCY.TYPE.INVALID with CURRENCY_CODE_LIST).
                if ($this->fedexAccountCurrencies !== null) {
                    $shipment = $request['requestedShipment'] ?? [];
                    $sent = array_filter([
                        $shipment['preferredCurrency'] ?? null,
                        $shipment['requestedPackageLineItems'][0]['declaredValue']['currency'] ?? null,
                        $shipment['customsClearanceDetail']['commodities'][0]['customsValue']['currency'] ?? null,
                    ]);
                    foreach ($sent as $code) {
                        if (!in_array(\App\Services\FedEx\FedExRateService::isoCurrencyCode($code), $this->fedexAccountCurrencies, true)) {
                            return Http::response(['errors' => [[
                                'code' => 'CURRENCY.TYPE.INVALID',
                                'message' => 'Currency type is invalid. Please update and try again.',
                                'parameterList' => [['key' => 'CURRENCY_CODE_LIST', 'value' => implode(',', $this->fedexAccountCurrencies)]],
                            ]]], 400);
                        }
                    }
                }
                if ($this->fedexDown) {
                    return Http::response(['errors' => [['code' => 'SERVICE.UNAVAILABLE.ERROR', 'message' => 'The service is currently unavailable.']]], 503);
                }
                if ($service === $this->failingService) {
                    return Http::response(['errors' => [['code' => 'SERVICE.UNAVAILABLE', 'message' => 'Unavailable']]], 400);
                }

                return Http::response(['output' => ['rateReplyDetails' => [[
                    'serviceType' => $service,
                    'serviceName' => $service,
                    'ratedShipmentDetails' => [['rateType' => 'ACCOUNT', 'currency' => $this->fedexCurrency, 'totalNetCharge' => $charges[$service] ?? 0]],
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
