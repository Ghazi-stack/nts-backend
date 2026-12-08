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
 * POST /api/web/orders/order-calculate on MySQL, through its real routes and
 * middleware, with real Sanctum tokens:
 *  - storefront requests calculate as before and ignore a client
 *    manualDiscount (ECOMAPI-05);
 *  - "type": "dashboard" requests need a valid dashboard (central) login with
 *    store access and add_order, on every request;
 *  - a manual discount session (manualDiscount starts it, session_token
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
class ZzManualDiscountCaptureTmpTest extends MysqlIntegrationTestCase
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

    public function test_capture_manual_discount_api_responses(): void
    {
        $out = [];
        $keep = function (string $name, $request, $response) use (&$out) {
            $out[$name] = ['request' => $request, 'status' => $response->status(), 'body' => $response->json()];
        };
        $token = $this->staffToken();
        $this->shopperToken();

        $req = ['manualDiscount' => 10];
        $keep('startA', $this->payload(['type' => 'dashboard'] + $req), $r = $this->dashboardCalculate($req, $token));
        $a = $r->json('data.session_token');
        $req = ['manualDiscount' => 3];
        $keep('startB', $this->payload(['type' => 'dashboard'] + $req), $r = $this->dashboardCalculate($req, $token));
        $b = $r->json('data.session_token');

        $req = ['session_token' => $a];
        $keep('calcA', $this->payload(['type' => 'dashboard'] + $req), $this->dashboardCalculate($req, $token));
        $req = ['session_token' => $b];
        $keep('calcB', $this->payload(['type' => 'dashboard'] + $req), $this->dashboardCalculate($req, $token));
        $req = ['session_token' => $a, 'manualDiscount' => 7.25];
        $keep('updateA', $this->payload(['type' => 'dashboard'] + $req), $this->dashboardCalculate($req, $token));

        // Errors
        $req = ['manualDiscount' => 10];
        $keep('err401NoToken', $req, $this->dashboardCalculate($req, null));
        $keep('err401BadToken', $req, $this->dashboardCalculate($req, '999|invalid'));
        $viewer = CentralUser::on('central')->findOrFail($this->staffMember('viewer@example.test', 1, ['view_orders']));
        $keep('err403NoAddOrder', $req, $this->dashboardCalculate($req, $this->tokenFor($viewer)));
        $keep('err422NoSession', ['type' => 'dashboard'], $this->dashboardCalculate([], $token));
        $keep('err422Negative', ['manualDiscount' => -5], $this->dashboardCalculate(['manualDiscount' => -5], $token));
        $keep('err404OtherStaffUpdate', [], $this->dashboardCalculate(['session_token' => $a, 'manualDiscount' => 90], $this->tokenFor(CentralUser::on('central')->findOrFail($this->staffMember('colleague2@example.test', 1, ['add_order'])))));
        $keep('storefrontTypeDashboardNoToken', ['type' => 'dashboard', 'manualDiscount' => 50], $this->dashboardCalculate(['manualDiscount' => 50], null));
        $keep('storefrontShopperTypeDashboard', ['type' => 'dashboard', 'manualDiscount' => 50], $this->dashboardCalculate(['manualDiscount' => 50], $this->shopperToken()));
        $keep('err404Forged', [], $this->dashboardCalculate(['session_token' => str_repeat('a', 64)], $token));
        $colleague = CentralUser::on('central')->findOrFail($this->staffMember('colleague@example.test', 1, ['add_order']));
        $keep('err404OtherStaff', [], $this->dashboardCalculate(['session_token' => $a], $this->tokenFor($colleague)));
        $keep('storefrontNoType', [], $this->calculate(['manualDiscount' => 50, 'session_token' => $a]));

        // Failed draft then retry (session A, 7.25 => 8086)
        $body = $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $a, 'amount' => 8811]);
        $keep('draftExistingFailed', $body, $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $body, $token));
        DB::table('pending_manual_discounts')->where('token_hash', hash('sha256', $a))->update(['claimed_at' => now()]);
        $body = $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $a, 'amount' => 8086]);
        $keep('draftExisting409', $body, $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $body, $token));
        DB::table('pending_manual_discounts')->update(['claimed_at' => null]);
        $keep('draftExisting', $body, $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $body, $token));
        $keep('draftExistingRetryAfterSuccess', $body, $this->dashboard('POST', '/api/dashboard/orders/existing-customer', $body, $token));
        $draft = DB::table('orders')->where('is_draft', 1)->where('id', '!=', $this->draft)->orderByDesc('id')->first();
        $out['draftRowExisting'] = (array) $draft;
        $out['manualDiscountRowsExisting'] = DB::table('manual_discounts')->where('order_id', $draft->id)->get()->map(fn ($r) => (array) $r)->all();
        $out['sessionsAfterExisting'] = DB::table('pending_manual_discounts')->count();

        // New customer with session B (3 => 8511)
        $body = $this->draftPayload([
            'email' => 'new.customer@example.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
            'firstName' => 'Alan', 'lastName' => 'Turing', 'amount' => 8511, 'session_token' => $b,
        ]);
        $keep('draftNew', $body, $this->dashboard('POST', '/api/dashboard/orders/new-customer', $body, $token));
        $out['sessionsAfterNew'] = DB::table('pending_manual_discounts')->count();

        // Existing draft
        $req = ['orderId' => (string) $draft->id];
        $keep('calcDraftWithManual', $this->payload(['type' => 'dashboard', 'orderId' => (string) $draft->id, 'manualDiscount' => 999]), $this->dashboardCalculate(['orderId' => (string) $draft->id, 'manualDiscount' => 999], $token));
        $keep('calcDraft', $this->payload(['type' => 'dashboard'] + $req), $this->dashboardCalculate($req, $token));
        $owner = CentralUser::on('central')->where('email', 'owner@example.test')->firstOrFail();
        $this->app['auth']->forgetGuards();
        $keep('getDrafts', ['isDraft' => 1], $this->withHeaders(['X-Store-Hash' => self::STORE_HASH, 'Authorization' => 'Bearer ' . $this->tokenFor($owner)])
            ->getJson('/api/dashboard/orders/get-draft-order?isDraft=1'));
        $keep('getDraftsStaffNoAllOrders', ['isDraft' => 1], $this->withHeaders(['X-Store-Hash' => self::STORE_HASH, 'Authorization' => 'Bearer ' . $token])
            ->getJson('/api/dashboard/orders/get-draft-order?isDraft=1'));

        // Expired
        $req = ['manualDiscount' => 1];
        $c = $this->dashboardCalculate($req, $token)->json('data.session_token');
        DB::table('pending_manual_discounts')->where('token_hash', hash('sha256', $c))->update(['expires_at' => now()->subMinute()]);
        $keep('err410Expired', [], $this->dashboardCalculate(['session_token' => $c], $token));

        file_put_contents('C:/Users/AHMEDR~1/AppData/Local/Temp/claude/s/447300974971/scratchpad/fix/captured.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertTrue(true);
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
        $this->assertArrayNotHasKey('session_token', $response->json('data'));
        $this->assertNotNull($response->headers->get('Server-Timing'));
    }

    /** A shopper's manualDiscount, orderId, action or sessionToken changes nothing. */
    public function test_a_shopper_supplied_manual_discount_is_ignored(): void
    {
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10])->json('data.amount'));
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10, 'orderId' => (string) $this->draft])->json('data.amount'));
        $this->assertSame(8811, $this->calculate(['manualDiscount' => 10, 'session_token' => str_repeat('a', 64)])->json('data.amount'));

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
            $this->assertSame(401, $response->status(), $case . ': ' . $response->getContent());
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
        $this->dashboardCalculate(['manualDiscount' => 10, 'session_token' => 'chosen-by-the-browser'], $this->staffToken())->assertStatus(404);
        $this->assertSame(0, DB::table('pending_manual_discounts')->count());

        $response = $this->dashboardCalculate(['manualDiscount' => 10], $this->staffToken());

        // 75.61 + 12.50 - 10
        $response->assertOk();
        $data = $response->json('data');
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertSame(7811, $data['amount']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $data['session_token']);
        $this->assertNotNull($data['sessionExpiresAt']);

        $row = DB::table('pending_manual_discounts')->sole();
        $this->assertSame(hash('sha256', $data['session_token']), $row->token_hash, 'Only the token hash is stored.');
        $this->assertSame(self::STORE_ID, (int) $row->store_id);
        $this->assertSame((int) $this->staff->id, (int) $row->staff_user_id);
        $this->assertEquals(10.0, (float) $row->discount_amount);
        $this->assertSame('USD', $row->currency_code);
        $this->assertTrue(now()->lt($row->expires_at));
    }

    /** Ordinary recalculation (session_token only) uses the saved discount with the latest inputs. */
    public function test_recalculation_uses_the_saved_discount_with_the_latest_inputs(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);

        $data = $this->dashboardCalculate(['session_token' => $session], $token)->json('data');
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertSame(7811, $data['amount']);
        $this->assertArrayNotHasKey('session_token', $data);
        // sessionToken is accepted as an alias.
        $this->assertEquals(10.0, $this->dashboardCalculate(['session_token' => $session], $token)->json('data.manualDiscount'));

        // Updated products, quantities, coupon and currency: the saved discount follows them.
        // EUR: 2 x 68.05 + 3 x 18.00 + 11.25 shipping - coupon 4.50 - manual 9.00 (10 USD)
        $data = $this->dashboardCalculate([
            'session_token' => $session,
            'products' => [['product_id' => self::LAMP, 'quantity' => 2], ['product_id' => $this->mug, 'quantity' => 3]],
            'coupon' => $this->coupon('SAVE5', 'per_total_discount', 5),
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9'],
        ], $token)->json('data');
        $this->assertEquals(9.0, $data['manualDiscount']);
        $this->assertEquals(4.5, $data['convertedCouponDiscount']);
        $this->assertEquals(187.85, $data['amountDecimal']);

        // Multi-address: applied once. 75.61 + 40 + 2 x 12.50 - 10
        $data = $this->dashboardCalculate([
            'session_token' => $session,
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

    /** session_token + manualDiscount replaces the saved amount; session_token alone never does. */
    public function test_a_session_token_with_a_manual_discount_updates_the_saved_amount(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);

        $data = $this->dashboardCalculate(['session_token' => $session, 'manualDiscount' => 7.25], $token)->json('data');
        $this->assertEquals(7.25, $data['manualDiscount']);
        $this->assertSame(8086, $data['amount']);

        $this->assertSame(8086, $this->dashboardCalculate(['session_token' => $session], $token)->json('data.amount'));
        $this->assertEquals(7.25, (float) DB::table('pending_manual_discounts')->value('discount_amount'));

        // In another currency: saved in that currency.
        $this->dashboardCalculate(['session_token' => $session, 'manualDiscount' => 9,
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9']], $token)->assertOk();
        $row = DB::table('pending_manual_discounts')->sole();
        $this->assertSame('EUR', $row->currency_code);
        $this->assertEquals(10.0, $this->dashboardCalculate(['session_token' => $session], $token)->json('data.manualDiscount'));

        // A failed calculation never saves the new amount.
        $this->dashboardCalculate(['session_token' => $session, 'manualDiscount' => 1, 'method_id' => 999], $token)->assertStatus(422);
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
        $this->assertEquals(10.0, $this->dashboardCalculate(['session_token' => $first], $token)->json('data.manualDiscount'));
        $this->assertEquals(3.0, $this->dashboardCalculate(['session_token' => $second], $token)->json('data.manualDiscount'));
        $this->assertEquals(0.0, $this->dashboardCalculate(['session_token' => $third], $token)->json('data.manualDiscount'));

        $this->dashboardCalculate(['session_token' => $second, 'manualDiscount' => 4], $token)->assertOk();
        $this->assertEquals(10.0, $this->dashboardCalculate(['session_token' => $first], $token)->json('data.manualDiscount'));
        $this->assertEquals(4.0, $this->dashboardCalculate(['session_token' => $second], $token)->json('data.manualDiscount'));
    }

    /** Forged tokens, and other staff members' or stores' sessions, are never usable. */
    public function test_forged_and_foreign_sessions_are_refused(): void
    {
        $token = $this->staffToken();
        $mine = $this->startDiscountSession(10, $token);

        $this->dashboardCalculate(['session_token' => str_repeat('a', 64)], $token)->assertStatus(404);
        $this->dashboardCalculate(['session_token' => str_repeat('a', 64), 'manualDiscount' => 5], $token)->assertStatus(404);

        // A colleague with add_order cannot use or change my session.
        $colleague = CentralUser::on('central')->findOrFail($this->staffMember('colleague@example.test', 1, ['add_order']));
        $colleagueToken = $this->tokenFor($colleague);
        $this->dashboardCalculate(['session_token' => $mine], $colleagueToken)->assertStatus(404);
        $this->dashboardCalculate(['session_token' => $mine, 'manualDiscount' => 50], $colleagueToken)->assertStatus(404);
        $this->assertEquals(10.0, (float) DB::table('pending_manual_discounts')->value('discount_amount'));

        // My own session saved for another store (legacy store 5) is not this store's.
        [$foreign, $hash] = \App\Models\PendingManualDiscount::newToken();
        DB::table('pending_manual_discounts')->insert([
            'token_hash' => $hash, 'store_id' => self::OTHER_STORE_ID, 'staff_user_id' => $this->staff->id,
            'discount_amount' => 50, 'currency_code' => 'USD', 'exchange_rate' => 1, 'expires_at' => now()->addHour(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->dashboardCalculate(['session_token' => $foreign], $token)->assertStatus(404);

        // Required fields: one of session_token, manualDiscount or orderId; no negative discount.
        $this->dashboardCalculate([], $token)->assertStatus(422);
        $this->dashboardCalculate(['manualDiscount' => null], $token)->assertStatus(422);
        $this->dashboardCalculate(['manualDiscount' => -1], $token)->assertStatus(422);
        $this->dashboardCalculate(['session_token' => $mine, 'manualDiscount' => -1], $token)->assertStatus(422);
        $this->assertSame(2, DB::table('pending_manual_discounts')->count());
        $this->assertEquals(10.0, (float) DB::table('pending_manual_discounts')->where('staff_user_id', $this->staff->id)->where('store_id', self::STORE_ID)->value('discount_amount'));
    }

    /** Expired sessions are refused; starting a session removes only the caller's expired ones. */
    public function test_expired_sessions(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);
        DB::table('pending_manual_discounts')->update(['expires_at' => now()->subMinute()]);

        $this->dashboardCalculate(['session_token' => $session], $token)->assertStatus(410);
        $this->dashboardCalculate(['session_token' => $session, 'manualDiscount' => 5], $token)->assertStatus(410);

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
        $this->dashboardCalculate(['session_token' => $newest], $this->staffToken())->assertOk();
        $this->travel(11)->hours();
        $this->dashboardCalculate(['session_token' => $newest], $this->staffToken())->assertOk();
    }

    /** The saved discount is capped as the draft will store it. */
    public function test_the_saved_discount_never_exceeds_the_merchandise(): void
    {
        $token = $this->staffToken();
        $session = $this->startDiscountSession(500, $token);

        $data = $this->dashboardCalculate(['session_token' => $session], $token)->json('data');
        $this->assertEquals(75.61, $data['manualDiscount']);
        $this->assertEquals(12.5, $data['amountDecimal']);

        $data = $this->dashboardCalculate(['session_token' => $session, 'coupon' => $this->coupon('SAVE5', 'per_total_discount', 5)], $token)->json('data');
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
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session, 'manualDiscount' => 999]), $token);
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
        $this->assertEquals(3.0, $this->dashboardCalculate(['session_token' => $other], $token)->json('data.manualDiscount'));

        // A retry with the used session cannot create a second discounted draft.
        $retry = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session]), $token);
        $this->assertSame(422, $retry->status(), $retry->getContent());
        $this->assertSame(2, DB::table('orders')->where('is_draft', 1)->count()); // the fixture draft + this one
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
            'sessionToken' => $session,   // the camelCase alias is accepted too
            'manualDiscount' => 999,
        ]), $token);
        $this->assertSame(200, $created->status(), $created->getContent());

        $draft = $this->latestDraft();
        $this->assertEquals(9.0, (float) $draft->manual_discount);
        $this->assertSame('EUR', $draft->currency_code);
        $this->assertNull($this->sessionRow($session));
    }

    /** A failed save keeps the session for a retry, which applies the discount once. */
    public function test_a_failed_draft_keeps_its_session_for_a_retry(): void
    {
        $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);

        // The draft total does not match (the shopper-facing amount changed): nothing is saved.
        $failed = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session, 'amount' => 8811]), $token);
        $this->assertSame(422, $failed->status(), $failed->getContent());
        $row = $this->sessionRow($session);
        $this->assertNotNull($row);
        $this->assertNull($row->claimed_at);

        $retry = $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session]), $token);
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
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session]), $token)->assertStatus(409);
        $this->assertSame(1, DB::table('orders')->where('is_draft', 1)->count());
        $this->assertNotNull($this->sessionRow($session));

        // An abandoned claim lapses.
        DB::table('pending_manual_discounts')->update(['claimed_at' => now()->subMinutes(5)]);
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session]), $token)->assertOk();
    }

    /** Draft creation checks the session itself: another staff member's, a forged or no session. */
    public function test_draft_creation_validates_the_session(): void
    {
        $this->shopperToken();
        $token = $this->staffToken();
        $session = $this->startDiscountSession(10, $token);
        $colleague = CentralUser::on('central')->findOrFail($this->staffMember('colleague@example.test', 1, ['add_order']));

        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session]), $this->tokenFor($colleague))->assertStatus(422);
        $this->dashboard('POST', '/api/dashboard/orders/existing-customer',
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => str_repeat('b', 64)]), $token)->assertStatus(422);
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
            $this->draftPayload(['customerId' => $this->customerId, 'session_token' => $session]), $token)->assertOk();
        $draft = $this->latestDraft();

        // Staff reopen it: no session needed; updated inputs keep the saved discount.
        $data = $this->dashboardCalculate(['orderId' => (string) $draft->id, 'manualDiscount' => 999], $token)->json('data');
        $this->assertEquals(10.0, $data['manualDiscount']);
        $this->assertSame(7811, $data['amount']);
        $this->assertArrayNotHasKey('session_token', $data);
        // EUR: 2 x 68.05 + 11.25 - coupon 4.50 - 9.00 (10 USD)
        $data = $this->dashboardCalculate([
            'orderId' => (string) $draft->id,
            'products' => [['product_id' => self::LAMP, 'quantity' => 2]],
            'coupon' => $this->coupon('SAVE5', 'per_total_discount', 5),
            'selectedCurrency' => ['id' => $this->eur, 'exchangeRate' => '0.9'],
        ], $token)->json('data');
        $this->assertEquals(9.0, $data['manualDiscount']);
        $this->assertEquals(133.85, $data['amountDecimal']);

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
        return $this->tokenFor($this->staff);
    }

    /** A dashboard login token, as the dashboard login issues it. */
    private function tokenFor(CentralUser $user): string
    {
        return $user->createToken('auth_token', ['*'], now()->addDay())->plainTextToken;
    }

    /** order-calculate as the dashboard calls it. */
    private function dashboardCalculate(array $extra, ?string $token)
    {
        return $this->calculate(['type' => 'dashboard'] + $extra, $token);
    }

    /** Starts a session (manualDiscount without session_token): its token. */
    private function startDiscountSession(float $amount, string $token, array $extra = []): string
    {
        $response = $this->dashboardCalculate(['manualDiscount' => $amount] + $extra, $token);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data.session_token');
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
