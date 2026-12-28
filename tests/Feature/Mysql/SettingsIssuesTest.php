<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\CheckoutSettingController;
use App\Http\Controllers\api\Admin\OrderNotificationController;
use App\Mail\GuestAccountMail;
use App\Mail\WelcomeLoginMail;
use App\Models\ProductContent;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Settings > Checkout through the real place-order on MySQL, plus the small
 * settings fixes (public store settings, notification address, descriptions).
 *
 * @group mysql
 */
class SettingsIssuesTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const FLAT_ID = 41; // flat 10.00 per order
    private const DEST = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'];
    private const HEADERS = ['X-Store-Hash' => 'store-abcdefghijkl', 'X-Session-ID' => 'settings-session'];

    private int $currencyId;
    private int $widgetId; // 25.00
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

        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
        ] + $stamps);
        $this->shopper = User::on('tenant')->findOrFail(DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
        ] + $stamps));
    }

    public function test_a_store_without_saved_settings_checks_out_as_before(): void
    {
        $this->getJson('/api/web/checkout/settings', self::HEADERS)->assertOk()
            ->assertJsonPath('data.accountRequirement', 'guest_allowed')
            ->assertJsonPath('data.confirmationContactEmail', 'sales@alpha.example')
            ->assertJsonPath('data.recaptchaSiteKey', null);

        $this->place(['comments' => 'Leave at the door'])->assertOk()->assertJsonPath('status', true);
        $this->assertSame('Leave at the door', DB::table('orders')->value('comments'));
        $this->assertSame(1, User::on('tenant')->count());
        Mail::assertNotSent(WelcomeLoginMail::class);
    }

    public function test_checkout_works_before_the_migration_is_run(): void
    {
        DB::statement('RENAME TABLE checkout_settings TO checkout_settings_away');
        try {
            $this->getJson('/api/web/checkout/settings', self::HEADERS)->assertOk();
            $this->place()->assertOk()->assertJsonPath('status', true);
        } finally {
            DB::statement('RENAME TABLE checkout_settings_away TO checkout_settings');
        }
    }

    public function test_saving_keeps_settings_that_are_not_sent(): void
    {
        $this->save(['couponField' => 'always']);
        $data = $this->save(['walletButtonsAtTop' => false]);
        $this->assertSame('always', $data['couponField']);
        $this->assertFalse($data['walletButtonsAtTop']);
        $this->assertSame(1, DB::table('checkout_settings')->count());
    }

    /** @dataProvider incomplete */
    public function test_settings_that_need_something_else_are_refused(array $settings, string $field): void
    {
        try {
            $this->save($settings);
            $this->fail('Saved');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertSame(0, DB::table('checkout_settings')->count());
    }

    public static function incomplete(): array
    {
        return [
            [['requireTerms' => true, 'termsType' => 'link'], 'termsUrl'],
            [['requireTerms' => true, 'termsType' => 'text'], 'termsText'],
            [['termsUrl' => 'http://alpha.example/terms'], 'termsUrl'],
            [['termsUrl' => 'javascript:alert(1)'], 'termsUrl'],
            [['checkoutType' => 'custom'], 'customCheckoutScriptUrl'],
            [['customCheckoutSriHash' => 'md5-abc'], 'customCheckoutSriHash'],
            [['addressAutocomplete' => true], 'googleMapsApiKey'],
            [['recaptchaEnabled' => true], 'recaptchaEnabled'],
            [['guestPrivacyConsent' => 'checkbox'], 'guestPrivacyConsent'],
            [['accountRequirement' => 'whatever'], 'accountRequirement'],
        ];
    }

    public function test_account_required_stops_guests_and_their_wallets_but_not_customers(): void
    {
        $this->save(['accountRequirement' => 'account_required']);

        $this->place()->assertStatus(422)->assertJsonPath('reason', 'account_required');
        $this->wallet()->assertStatus(422)->assertJsonPath('reason', 'account_required');
        $this->assertSame(0, DB::table('orders')->count());

        Sanctum::actingAs($this->shopper);
        $this->place(['email' => 'ada@example.test'])->assertOk()->assertJsonPath('status', true);
    }

    public function test_an_offline_order_cannot_skip_the_check_with_a_payment_intent_id(): void
    {
        $this->save(['accountRequirement' => 'account_required']);
        $this->place(['paymentIntentId' => 'pi_fake'])->assertStatus(422)->assertJsonPath('reason', 'account_required');
    }

    public function test_an_account_is_created_after_a_guest_order(): void
    {
        $this->save(['accountRequirement' => 'auto_create']);
        $this->place()->assertOk()->assertJsonPath('status', true);

        $user = User::on('tenant')->where('email', 'guest@example.test')->firstOrFail();
        $order = DB::table('orders')->first();
        $this->assertSame((int) $order->customer_id, (int) $user->customer_id);
        $this->assertSame([self::STORE_ID, 2], [(int) $user->store_id, (int) $user->userRole]);
        $this->assertNull(DB::table('customers')->where('id', $user->customer_id)->value('user_type'));
        Mail::assertSent(WelcomeLoginMail::class, fn ($mail) => $mail->hasTo('guest@example.test') && str_contains($mail->resetLink, 'https://alpha.example/auth/reset-password?token='));
        Mail::assertNotSent(GuestAccountMail::class);

        // The same email again: no second account.
        $this->place()->assertOk();
        $this->assertSame(2, User::on('tenant')->count());
    }

    public function test_existing_accounts(): void
    {
        $check = fn (string $email) => $this->postJson('/api/web/checkout/customer-check', ['email' => $email], self::HEADERS)->assertOk()->json('data.action');

        $this->assertSame('continue', $check('ada@example.test'));

        $this->save(['existingAccounts' => 'prompt_sign_in']);
        $this->assertSame('prompt_sign_in', $check('ADA@example.test'));
        $this->assertSame('continue', $check('guest@example.test'));
        $this->place(['email' => 'ada@example.test'])->assertOk();

        $this->save(['existingAccounts' => 'require_sign_in']);
        $this->assertSame('require_sign_in', $check('ada@example.test'));
        $this->place(['email' => 'Ada@example.test'])->assertStatus(422)->assertJsonPath('reason', 'sign_in_required');
        $this->wallet()->assertStatus(422)->assertJsonPath('reason', 'sign_in_required');
        $this->place()->assertOk();
    }

    public function test_terms_consent_phone_and_comments(): void
    {
        $this->security(['privacyPolicyUrl' => 'https://alpha.example/privacy']);
        $this->save([
            'requireTerms' => true, 'termsType' => 'text', 'termsText' => 'Our terms', 'guestPrivacyConsent' => 'checkbox',
            'phoneValidation' => true, 'allowOrderComments' => false,
        ]);

        $this->place()->assertStatus(422)->assertJsonPath('reason', 'privacy_consent_required')->assertJsonStructure(['errors' => ['privacyPolicyConsent']]);
        $input = ['privacyPolicyConsent' => true];
        $this->place($input + ['phone' => '0300 1234567'])->assertStatus(422)->assertJsonPath('reason', 'invalid_phone');
        $input += ['phone' => '+1 (415) 555-2671'];
        $this->place($input)->assertStatus(422)->assertJsonPath('reason', 'terms_required');
        $this->assertSame(0, DB::table('orders')->count());

        $this->place($input + ['termsAccepted' => true, 'comments' => 'Hidden'])->assertOk()->assertJsonPath('status', true);
        $this->assertNull(DB::table('orders')->value('comments'));
    }

    public function test_recaptcha_is_checked_with_google(): void
    {
        $this->security(['recaptchaSiteKey' => 'site-key', 'recaptchaSecretKey' => 'secret-key']);
        $this->save(['recaptchaEnabled' => true]);
        Http::fake(['www.google.com/recaptcha/*' => fn ($request) => Http::response(['success' => $request['response'] === 'good'])]);

        $this->getJson('/api/web/checkout/settings', self::HEADERS)->assertJsonPath('data.recaptchaSiteKey', 'site-key')->assertDontSee('secret-key');
        $this->place()->assertStatus(422)->assertJsonPath('reason', 'recaptcha_failed');
        $this->place(['recaptchaToken' => 'bad'])->assertStatus(422);
        $this->place(['recaptchaToken' => 'good'])->assertOk()->assertJsonPath('status', true);
        Http::assertSent(fn ($request) => $request['secret'] === 'secret-key');
    }

    public function test_the_public_store_settings_do_not_hold_the_recaptcha_secret(): void
    {
        $this->security(['recaptchaSiteKey' => 'site-key', 'recaptchaSecretKey' => 'secret-key']);
        $this->getJson('/api/web/store-setting/get-store-setting', self::HEADERS)->assertOk()
            ->assertJsonPath('data.0.securityPrivacy.recaptchaSiteKey', 'site-key')->assertDontSee('secret-key');
    }

    public function test_the_store_email_is_offered_for_order_notifications(): void
    {
        $this->request('GET', '/');
        $answer = app(OrderNotificationController::class)->getSettings()->getData(true);
        $this->assertNull($answer['data']);
        $this->assertSame('sales@alpha.example', $answer['defaultEmailAddress']);
    }

    public function test_descriptions_are_cleaned_when_saved(): void
    {
        $content = ProductContent::create([
            'store_id' => self::STORE_ID, 'product_id' => $this->widgetId,
            'description' => '<p>Good</p><script>alert(1)</script>', 'warranty' => '<b onclick="x()">1 year</b>',
        ])->fresh();
        $this->assertSame('<p>Good</p>', $content->description);
        $this->assertSame('<b>1 year</b>', $content->warranty);

        DB::table('product_contents')->update(['description' => '<p>Old</p><img src="x" onerror="alert(1)">']);
        $this->artisan('products:clean-descriptions')->assertSuccessful();
        $this->assertStringContainsString('onerror', $content->fresh()->description);
        $this->artisan('products:clean-descriptions', ['--apply' => true])->assertSuccessful();
        $this->assertStringNotContainsString('onerror', $content->fresh()->description);
    }

    public function test_the_shipping_origin_never_falls_back_to_the_united_states(): void
    {
        $save = fn (string $country) => app(\App\Http\Controllers\API\FedEx\StoreShippingAddressController::class)->store(
            $this->request('POST', '/', ['addressLine1' => '1 Street', 'city' => 'City', 'postalCode' => '12345', 'country' => $country])
        )->getData(true)['data']['countryCode'];

        $this->assertSame(['GB', 'US', 'QA', 'DE'], [$save('United Kingdom'), $save('United States'), $save('qatar'), $save('DE')]);
        $this->expectException(ValidationException::class);
        $save('Narnia');
    }

    public function test_only_a_public_domain_name_is_looked_up(): void
    {
        $this->assertSame('www.example.co.uk', \App\Services\DomainStatus::host('https://www.Example.co.uk/shop'));
        foreach ([null, '', '#', 'http://localhost:3000', 'http://127.0.0.1', 'http://[::1]/', 'https://intranet'] as $url) {
            $this->assertNull(\App\Services\DomainStatus::host($url), (string) $url);
        }
    }

    // ------------------------------------------------------------ helpers

    private function save(array $settings): array
    {
        return app(CheckoutSettingController::class)->update($this->request('PUT', '/', $settings))->getData(true)['data'];
    }

    private function security(array $values): void
    {
        DB::table('store_settings')->update(['securityPrivacy' => json_encode($values)]);
    }

    private function wallet()
    {
        return $this->postJson('/api/web/stripe/express-checkout/create-intent', [
            'products' => [['product_id' => $this->widgetId, 'quantity' => 1]], 'methodId' => self::FLAT_ID, 'destination' => self::DEST,
        ], self::HEADERS);
    }

    /** One widget with flat shipping, cash on delivery: 35.00. */
    private function place(array $extra = [])
    {
        return $this->postJson('/api/web/orders/place-order', $extra + $this->body([[$this->widgetId, 1]], [], true) + [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
            'firstName' => 'Grace', 'lastName' => 'Hopper', 'email' => 'guest@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            'amount' => 3500, 'shippingCost' => 10,
        ], self::HEADERS + ['Idempotency-Key' => uniqid('settings-', true)]);
    }

    private function body(array $lines, array $extra, bool $shipping): array
    {
        return $extra + ($lines === [] ? [] : ['products' => array_map(fn ($line) => ['product_id' => $line[0], 'quantity' => $line[1]], $lines)]) + [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
        ] + ($shipping ? ['method_id' => self::FLAT_ID, 'destination' => self::DEST] : []);
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
