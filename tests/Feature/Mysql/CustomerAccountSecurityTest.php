<?php

namespace Tests\Feature\Mysql;

use App\Models\Customer;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use App\Services\TenantDatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Storefront customer accounts: check-token store exposure, 422 contracts,
 * update-customer IDOR and current-password check, password rules, token
 * revocation, account-settings email sync, 2FA flag and address shapes
 * (audit §9 findings 1, 6, 7, 11, 25, 26, 33, 34, 38).
 */
class CustomerAccountSecurityTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;          // stores.legacy_store_id
    private const REGISTRY_ID = 1;       // stores.id
    private const OTHER_STORE_ID = 5;
    private const STORE_HASH = 'store-abcdefghijkl';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => self::REGISTRY_ID, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID,
            'name' => 'Alpha Store', 'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'db_host' => 'db.internal.example', 'db_port' => 3306,
            'db_username' => 'tenant_user_secret', 'db_password_encrypted' => 'encrypted-password-secret',
            'stripe_account_id' => 'acct_secret123', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', self::REGISTRY_ID)->first();

        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        // customerLogin / checkCustomerToken reconnect explicitly; the test tenant is already connected.
        $manager = Mockery::mock(TenantDatabaseManager::class);
        $manager->shouldReceive('connectForStore')->zeroOrMoreTimes();
        $manager->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantDatabaseManager::class, $manager);
    }

    // ------------------------------------------------------------ finding 1: check-token

    public function test_check_token_returns_only_storefront_safe_store_fields(): void
    {
        [$user] = $this->shopper('ada@example.test');
        $token = $this->login('ada@example.test')->assertOk()->json('token');

        $response = $this->request('POST', '/api/web/customer/check-token', token: $token)->assertOk();

        $store = $response->json('store');
        foreach (['db_host', 'db_username', 'db_password_encrypted', 'db_port', 'tenant_database', 'provisioning_status', 'stripe_account_id', 'stripe_livemode'] as $secret) {
            $this->assertArrayNotHasKey($secret, $store);
        }
        $body = $response->getContent();
        $this->assertStringNotContainsString('encrypted-password-secret', $body);
        $this->assertStringNotContainsString('tenant_user_secret', $body);
        $this->assertStringNotContainsString('db.internal.example', $body);

        // camelCase keys only (no snake_case duplicates); storeId is the operational id.
        $this->assertSame(self::REGISTRY_ID, $store['id']);
        $this->assertSame(self::STORE_ID, $store['legacyStoreId']);
        $this->assertArrayNotHasKey('legacy_store_id', $store);
        $this->assertSame(self::STORE_ID, $store['storeId']);
        $this->assertSame(self::STORE_HASH, $store['storeHash']);
        $this->assertSame('https://alpha.example', $store['baseUrl']);
        $response->assertJsonPath('customer.id', $user->customer_id);
    }

    public function test_register_returns_a_safe_store_and_city_zip_on_the_customer(): void
    {
        $response = $this->request('POST', '/api/user/register', [
            'userRole' => 2, 'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'new@example.test',
            'password' => 'secret12', 'city' => 'Springfield', 'zip' => '62701',
        ])->assertCreated();

        foreach (['db_host', 'db_username', 'db_password_encrypted', 'db_port', 'tenant_database', 'provisioning_status', 'stripe_account_id'] as $secret) {
            $this->assertArrayNotHasKey($secret, $response->json('store'));
        }
        $response->assertJsonPath('store.storeHash', self::STORE_HASH)
            ->assertJsonPath('customer.city', 'Springfield')  // `city` accepted as alias of `suburb`
            ->assertJsonPath('customer.zip', '62701');
    }

    // ------------------------------------------------------------ findings 11 / 16: 422 contracts

    public function test_customer_login_validation_failure_is_422_with_field_errors(): void
    {
        $this->request('POST', '/api/customer-login', ['password' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['email'])->assertJsonStructure(['message', 'errors']);

        // Without Accept: application/json it is still a JSON 422, never a redirect or 500.
        $response = $this->post('/api/customer-login', ['email' => 'not-an-email'], ['X-Store-Hash' => self::STORE_HASH]);
        $response->assertStatus(422);
        $this->assertSame(['email', 'password'], array_keys($response->json('errors')));
    }

    public function test_reset_password_validation_failure_is_422_with_field_errors(): void
    {
        $this->request('POST', '/api/user/reset-password', ['email' => 'ada@example.test', 'token' => 't', 'password' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors(['password'])->assertJsonStructure(['message', 'errors']);
    }

    // ------------------------------------------------------------ finding 6: reset-password enumeration

    public function test_reset_password_answers_the_same_for_unknown_email_and_wrong_token(): void
    {
        $this->shopper('ada@example.test');

        $unknown = $this->request('POST', '/api/user/reset-password', ['email' => 'nobody@example.test', 'token' => 'abc', 'password' => 'newSecret1']);
        $wrongToken = $this->request('POST', '/api/user/reset-password', ['email' => 'ada@example.test', 'token' => 'abc', 'password' => 'newSecret1']);

        $unknown->assertStatus(400);
        $wrongToken->assertStatus(400);
        $this->assertSame($wrongToken->json(), $unknown->json());
    }

    public function test_reset_password_with_a_valid_token_resets_and_revokes_sessions(): void
    {
        [$user] = $this->shopper('ada@example.test');
        $user->createToken('customerToken', ['*'], now()->addDay());
        $resetToken = Password::broker()->createToken($user);

        $this->request('POST', '/api/user/reset-password', ['email' => 'ada@example.test', 'token' => $resetToken, 'password' => 'newSecret1'])
            ->assertOk()->assertJsonPath('status', true);

        $this->assertTrue(Hash::check('newSecret1', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    // ------------------------------------------------------------ finding 6: update-customer

    public function test_update_customer_rejects_another_customers_id(): void
    {
        $this->shopper('ada@example.test');
        [, $other] = $this->shopper('grace@example.test');
        $token = $this->login('ada@example.test')->json('token');

        $this->request('PUT', '/api/web/customers/update-customer/' . $other->id, ['firstName' => 'Hacked'], $token)
            ->assertForbidden();
        $this->assertSame('Grace', $other->fresh()->first_name);
    }

    public function test_update_customer_rejects_a_shopper_of_another_store(): void
    {
        [$user, $customer] = $this->shopper('ada@example.test');
        $token = $this->login('ada@example.test')->json('token');
        $user->forceFill(['store_id' => self::OTHER_STORE_ID])->save();

        $this->request('PUT', '/api/web/customers/update-customer/' . $customer->id, ['firstName' => 'Hacked'], $token)
            ->assertForbidden();
    }

    public function test_update_customer_password_change_requires_the_current_password(): void
    {
        [$user, $customer] = $this->shopper('ada@example.test');
        $token = $this->login('ada@example.test')->json('token');
        $url = '/api/web/customers/update-customer/' . $customer->id;

        $this->request('PUT', $url, ['password' => 'newSecret1', 'password_confirmation' => 'newSecret1'], $token)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['currentPassword']]);
        $this->request('PUT', $url, ['currentPassword' => 'wrong-one', 'password' => 'newSecret1', 'password_confirmation' => 'newSecret1'], $token)
            ->assertForbidden()->assertJsonPath('message', 'Current password is incorrect.');
        $this->request('PUT', $url, ['currentPassword' => 'secret12', 'password' => 'short7x', 'password_confirmation' => 'short7x'], $token)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
        $this->assertTrue(Hash::check('secret12', $user->fresh()->password));

        $otherSession = $user->createToken('customerToken', ['*'], now()->addDay())->accessToken;
        $this->request('PUT', $url, ['currentPassword' => 'secret12', 'password' => 'newSecret1', 'password_confirmation' => 'newSecret1'], $token)
            ->assertOk();

        $this->assertTrue(Hash::check('newSecret1', $user->fresh()->password));
        $this->assertNull($otherSession->fresh(), 'other sessions are signed out');
        $this->request('POST', '/api/web/customer/check-token', token: $token)->assertOk(); // current session kept
    }

    public function test_update_customer_without_password_needs_no_current_password(): void
    {
        [, $customer] = $this->shopper('ada@example.test');
        $token = $this->login('ada@example.test')->json('token');

        $this->request('PUT', '/api/web/customers/update-customer/' . $customer->id, ['firstName' => 'Augusta'], $token)
            ->assertOk()->assertJsonPath('data.firstName', 'Augusta');
    }

    // ------------------------------------------------------------ findings 26 / 33: account settings

    public function test_account_settings_email_change_updates_the_customer_record(): void
    {
        [$user, $customer] = $this->shopper('ada@example.test');
        $token = $this->login('ada@example.test')->json('token');

        $this->request('POST', '/api/web/customers/account-settings', ['email' => 'ada.king@example.test'], $token)
            ->assertOk()->assertJsonPath('customer.email', 'ada.king@example.test');

        $this->assertSame('ada.king@example.test', $user->fresh()->email);
        $this->assertSame('ada.king@example.test', $customer->fresh()->email);
    }

    public function test_account_settings_accepts_a_short_existing_password_but_requires_8_for_the_new_one(): void
    {
        [$user] = $this->shopper('ada@example.test', password: 'abc123'); // registered when 6 was allowed
        $token = $this->login('ada@example.test', 'abc123')->json('token');

        $this->request('POST', '/api/web/customers/account-settings', ['currentPassword' => 'abc123', 'password' => 'short7x', 'password_confirmation' => 'short7x'], $token)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);

        $otherSession = $user->createToken('customerToken', ['*'], now()->addDay())->accessToken;
        $this->request('POST', '/api/web/customers/account-settings', ['currentPassword' => 'abc123', 'password' => 'newSecret1', 'password_confirmation' => 'newSecret1'], $token)
            ->assertOk();

        $this->assertTrue(Hash::check('newSecret1', $user->fresh()->password));
        $this->assertNull($otherSession->fresh());
    }

    public function test_register_requires_8_characters_for_a_customer_password(): void
    {
        $this->request('POST', '/api/user/register', [
            'userRole' => 2, 'firstName' => 'Ada', 'email' => 'new@example.test', 'password' => 'abc1234',
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
    }

    // ------------------------------------------------------------ finding 7: customer 2FA flag

    public function test_customer_with_a_2fa_flag_logs_in_instead_of_failing(): void
    {
        [$user] = $this->shopper('ada@example.test');
        $user->forceFill(['two_factor_enabled' => true, 'two_factor_type' => 'email'])->save();

        $this->login('ada@example.test')->assertOk()->assertJsonPath('status', true)
            ->assertJsonMissingPath('two_factor_required');
        $this->assertNotEmpty($this->login('ada@example.test')->json('token'));
    }

    // ------------------------------------------------------------ finding 38: token revocation

    public function test_login_revokes_the_registration_token_and_earlier_login_tokens(): void
    {
        $registered = $this->request('POST', '/api/user/register', [
            'userRole' => 2, 'firstName' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret12',
        ])->assertCreated();
        $registrationToken = $registered->json('token');
        $this->request('POST', '/api/web/customer/check-token', token: $registrationToken)->assertOk();

        $firstLogin = $this->login('ada@example.test')->json('token');
        $this->request('POST', '/api/web/customer/check-token', token: $registrationToken)->assertUnauthorized();

        $secondLogin = $this->login('ada@example.test')->json('token');
        $this->request('POST', '/api/web/customer/check-token', token: $firstLogin)->assertUnauthorized();
        $this->request('POST', '/api/web/customer/check-token', token: $secondLogin)->assertOk();
    }

    public function test_both_logout_routes_revoke_a_registration_token(): void
    {
        foreach (['/api/user/logout' => 'Logout successful', '/api/web/customer/logout' => 'Customer logout successful'] as $url => $message) {
            DB::table('users')->delete();
            DB::table('customers')->delete();
            $token = $this->request('POST', '/api/user/register', [
                'userRole' => 2, 'firstName' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret12',
            ])->assertCreated()->json('token');

            $this->request('POST', $url, token: $token)->assertOk()->assertJsonPath('message', $message);
            $this->request('POST', '/api/web/customer/check-token', token: $token)->assertUnauthorized();
        }
    }

    // ------------------------------------------------------------ finding 25: guest rows at registration

    public function test_registration_never_claims_guest_checkouts_by_an_unverified_email(): void
    {
        $guest = $this->guestCustomer('ada@example.test');
        $guestOrder = $this->guestOrder($guest->id);

        $response = $this->request('POST', '/api/user/register', [
            'userRole' => 2, 'firstName' => 'Mallory', 'email' => 'ada@example.test', 'password' => 'secret12',
        ])->assertCreated();

        // A new customer for the account; the guest row and its order stay guest.
        $this->assertNotSame($guest->id, $response->json('customer.id'));
        $this->assertSame('guest', $guest->fresh()->user_type);
        $this->assertSame('Guest', $guest->fresh()->first_name);
        $this->assertNull(DB::table('orders')->where('id', $guestOrder)->value('user_id'));
        $this->assertSame('guest', DB::table('orders')->where('id', $guestOrder)->value('user_type'));

        // The new account cannot list the guest order.
        $token = $response->json('token');
        $orders = $this->request('GET', '/api/web/customers/my-orders', token: $token)->assertOk()->getContent();
        $this->assertStringNotContainsString((string) (600000 + $guest->id), $orders);
    }

    // ------------------------------------------------------------ finding 34: address shapes

    public function test_address_list_and_my_addresses_carry_camel_case_keys(): void
    {
        [, $customer] = $this->shopper('ada@example.test');
        DB::table('customer_addresses')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $customer->id, 'first_name' => 'Ada', 'last_name' => 'L',
            'phone_number' => '555', 'address_line_1' => '12 Main St', 'city' => 'Springfield', 'zip' => '62701',
            'country' => 'US', 'type' => 'Commercial', 'is_default' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $token = $this->login('ada@example.test')->json('token');

        $item = $this->request('GET', '/api/web/customer-address/list', token: $token)->assertOk()
            ->json('data.customerAddresses.0');
        // `type` is the record kind; snake_case duplicates are not returned.
        $this->assertSame('customer_address', $item['type']);
        $this->assertArrayNotHasKey('address_type', $item);
        $this->assertArrayNotHasKey('address_line_1', $item);
        $this->assertSame('Commercial', $item['addressType']);
        $this->assertSame('12 Main St', $item['addressLine1']);
        $this->assertSame('Ada', $item['firstName']);
        $this->assertTrue($item['isDefault']);
        $this->assertSame($customer->id, $item['customerId']);

        $mine = $this->request('GET', '/api/web/customers/my-addresses', token: $token)->assertOk()->json('addresses.0');
        $this->assertSame($mine['addressId'], $mine['id']);
        $this->assertSame('Ada', $mine['firstName']);
        $this->assertSame('555', $mine['phoneNumber']);
        $this->assertSame('Commercial', $mine['addressType']);
        $this->assertTrue($mine['isDefault']);
    }

    // ------------------------------------------------------------ helpers

    private function request(string $method, string $url, array $data = [], ?string $token = null)
    {
        // Each call is a new request: no guard state carried over.
        $this->app['auth']->forgetGuards();

        $headers = ['X-Store-Hash' => self::STORE_HASH];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $this->json($method, $url, $data, $headers);
    }

    private function login(string $email, string $password = 'secret12')
    {
        return $this->request('POST', '/api/customer-login', ['email' => $email, 'password' => $password]);
    }

    /** @return array{0: User, 1: Customer} */
    private function shopper(string $email, string $password = 'secret12'): array
    {
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => ucfirst(strtok($email, '@')), 'last_name' => 'Test',
            'email' => $email, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $userId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => $email, 'email' => $email,
            'password' => bcrypt($password), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [User::on('tenant')->findOrFail($userId), Customer::findOrFail($customerId)];
    }

    private function guestCustomer(string $email): Customer
    {
        $id = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Guest', 'email' => $email, 'user_type' => 'guest',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Customer::findOrFail($id);
    }

    private function guestOrder(int $customerId): int
    {
        return DB::table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'order_number' => (string) (600000 + $customerId), 'is_draft' => 0,
            'customer_id' => $customerId, 'user_type' => 'guest', 'status' => 'Awaiting Fulfillment',
            'total_amount' => 20, 'shipping_cost' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
