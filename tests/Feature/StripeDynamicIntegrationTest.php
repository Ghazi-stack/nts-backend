<?php

namespace Tests\Feature;

use App\Exceptions\StripeAccountUnavailableException;
use App\Exceptions\StripePaymentIntentMismatchException;
use App\Http\Controllers\api\Web\StripeConnectController;
use App\Models\Payment;
use App\Models\StoreStripeCurrencyConnection;
use App\Services\StripeAccountStatusService;
use App\Services\StripeConnectAccountResolver;
use App\Services\StripeConnectedPaymentService;
use App\Services\StripePaymentSettingsResolver;
use App\Services\StripeWebhookEventLedger;
use App\Services\TenantCredentialResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\Stripe;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Integration coverage for the currency-specific (dynamic) Stripe flow and
 * its legacy platform-mode fallback. Real routes, real webhook signature
 * verification and the real Stripe SDK are used; only Stripe's network hop
 * is replaced by FakeStripeHttpClient. No request reaches Stripe.
 */
class StripeDynamicIntegrationTest extends TestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const OTHER_STORE_HASH = 'store-zyxwvutsrqpo';
    private const STORE_ID = 10;
    private const OTHER_STORE_ID = 20;
    private const WEBHOOK_SECRET = 'whsec_test_integration';

    private FakeStripeHttpClient $stripeApi;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => true,
            'services.stripe.secret' => 'sk_test_legacy_platform',
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.webhook_secret' => self::WEBHOOK_SECRET,
            'services.stripe.connect.webhook_secret' => self::WEBHOOK_SECRET,
            'services.stripe.connect.sandbox.secret' => 'sk_test_connect_platform',
            'services.stripe.connect.sandbox.key' => 'pk_test_connect_platform',
            'services.stripe.connect.sandbox.client_id' => 'ca_test_platform',
            'services.stripe.connect.sandbox.redirect_uri' => 'https://example.test/api/web/stripe/connect/callback',
            'services.stripe.connect.sandbox.webhook_secret' => self::WEBHOOK_SECRET,
            'services.stripe.connect.live.secret' => 'sk_live_connect_platform',
            'services.stripe.connect.live.key' => 'pk_live_connect_platform',
            'app.dashboard_url' => '',
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        DB::purge('central');
        DB::purge('tenant');
        // Models without an explicit connection (e.g. OrderTimeline) use the
        // tenant connection during requests, as ConnectTenantDatabase does.
        DB::setDefaultConnection('tenant');

        $this->buildSchema();

        foreach ([
            '2026_12_01_000001_create_stripe_webhook_events_table.php',
            '2026_12_01_000002_add_account_status_to_store_stripe_currency_connections.php',
        ] as $migration) {
            (require database_path('migrations/tenant/' . $migration))->up();
        }

        $stores = [
            self::STORE_HASH => DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->first(),
            self::OTHER_STORE_HASH => DB::connection('central')->table('stores')->where('store_hash', self::OTHER_STORE_HASH)->first(),
        ];
        $tenantResolver = Mockery::mock(TenantCredentialResolver::class);
        $tenantResolver->shouldReceive('connectByStoreHash')->andReturnUsing(fn ($hash) => $stores[$hash] ?? null);
        $tenantResolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $tenantResolver);

        $this->stripeApi = new FakeStripeHttpClient();
        ApiRequestor::setHttpClient($this->stripeApi);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Account capability (connected but unable to charge in a currency)
    // ------------------------------------------------------------------

    public function test_account_status_is_read_from_stripe_account_and_country_spec(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', true))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp', 'eur']]);

        $service = app(StripeAccountStatusService::class);
        $status = $service->fetch('acct_gb', 'sandbox');

        $this->assertTrue($status['chargesEnabled']);
        $this->assertSame('active', $status['cardPayments']);
        $this->assertSame(['GBP', 'EUR'], $status['supportedCurrencies']);
        $this->assertSame('Bearer sk_test_connect_platform', $this->stripeApi->authorizationFor(0));
        $this->assertTrue($service->evaluate($status, 'GBP')['available']);
        $this->assertSame('currency_not_supported', $service->evaluate($status, 'JPY')['reason']);
        $this->assertSame('charges_disabled', $service->evaluate(['chargesEnabled' => false], 'GBP')['reason']);
        // No capability record: never assumed able to charge.
        $this->assertSame(
            ['available' => false, 'reason' => 'account_unverified', 'verified' => false],
            $service->evaluate(null, 'GBP')
        );
    }

    public function test_oauth_callback_rejects_account_that_cannot_charge_in_the_selected_currency(): void
    {
        $this->currency('JPY', transactional: true);
        Http::fake([
            'connect.stripe.com/oauth/token' => Http::response([
                'stripe_user_id' => 'acct_gb', 'access_token' => 'sk_access', 'livemode' => false,
            ]),
            'connect.stripe.com/oauth/deauthorize' => Http::response(['stripe_user_id' => 'acct_gb']),
        ]);
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', true))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp']]);
        $this->cacheState('state-jpy', 'sandbox', 'JPY');

        $this->getJson('/api/web/stripe/connect/callback?state=state-jpy&code=ac_test')
            ->assertStatus(422)
            ->assertJsonPath('message', 'This Stripe account cannot accept payments in JPY. Connect an account that supports JPY.');

        $this->assertSame(0, StoreStripeCurrencyConnection::count());
        $this->assertSame(0, DB::connection('central')->table('stripe_currency_accounts')->count());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'oauth/deauthorize'));
    }

    public function test_oauth_callback_stores_capabilities_with_the_currency_connection(): void
    {
        $this->currency('GBP', transactional: true);
        Http::fake(['connect.stripe.com/oauth/token' => Http::response([
            'stripe_user_id' => 'acct_gb', 'access_token' => 'sk_access', 'livemode' => false,
        ])]);
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', true))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp']]);
        $this->cacheState('state-gbp', 'sandbox', 'GBP');

        $this->getJson('/api/web/stripe/connect/callback?state=state-gbp&code=ac_test')->assertOk();

        $connection = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->firstOrFail();
        $this->assertSame('acct_gb', $connection->stripe_account_id);
        $this->assertTrue($connection->account_status['chargesEnabled']);
        $this->assertSame(['GBP'], $connection->account_status['supportedCurrencies']);
        $this->assertSame('GBP', DB::connection('central')->table('stripe_currency_accounts')->value('currency'));
    }

    public function test_connected_account_that_cannot_charge_is_blocked_for_payments_and_hidden_on_storefront(): void
    {
        $this->connect('GBP', 'acct_gb', status: ['chargesEnabled' => false, 'supportedCurrencies' => ['GBP']]);
        $this->connect('EUR', 'acct_eu', status: ['chargesEnabled' => true, 'cardPayments' => 'active', 'supportedCurrencies' => ['EUR']]);
        $this->stripeSettingsActive();

        try {
            app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'GBP');
            $this->fail('An account without charges enabled must not be used.');
        } catch (StripeAccountUnavailableException $e) {
            $this->assertSame('charges_disabled', $e->reason);
        }
        $this->assertSame(
            ['stripe_account' => 'acct_eu'],
            app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'EUR')
        );

        $this->getJson('/api/web/payment-methods?currency=GBP', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->assertJsonCount(0, 'data.paymentMethods');
        $this->getJson('/api/web/payment-methods?currency=EUR', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()
            ->assertJsonPath('data.paymentMethods.0.stripeAccountId', 'acct_eu')
            ->assertJsonPath('data.paymentMethods.0.stripeAccountMode', 'connect')
            ->assertJsonPath('data.paymentMethods.0.stripeEnvironment', 'sandbox')
            ->assertJsonPath('data.paymentMethods.0.stripeCurrency', 'EUR')
            ->assertJsonPath('data.paymentMethods.0.publishableKey', 'pk_test_connect_platform')
            ->assertDontSee('sk_test_connect_platform')
            ->assertDontSee('sk_access');
    }

    public function test_legacy_mode_payments_require_no_connection_and_ignore_existing_ones(): void
    {
        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
        ]);
        // GBP has no connection at all; EUR has one that cannot charge.
        $this->connect('EUR', 'acct_eu', status: ['chargesEnabled' => false]);

        foreach (['GBP', 'EUR', 'USD'] as $currency) {
            $this->assertSame([], app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, $currency));
            $this->assertSame('sk_test_legacy_platform', Stripe::getApiKey());
        }

        // Platform PaymentMethod + PaymentIntent: no Stripe-Account header.
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_platform', ['id' => 'pm_platform', 'object' => 'payment_method', 'type' => 'card'])
            ->on('POST', '/v1/payment_intents', $this->intentPayload('pi_platform', 'requires_capture'));
        $payments = app(StripeConnectedPaymentService::class);
        $this->assertTrue($payments->isPaymentMethodAvailable('pm_platform', []));
        $payments->createPaymentIntent(['amount' => 2500, 'currency' => 'usd', 'payment_method' => 'pm_platform'], []);
        $this->assertNull($this->stripeApi->stripeAccountHeaderFor(0));
        $this->assertNull($this->stripeApi->stripeAccountHeaderFor(1));
        $this->assertSame('Bearer sk_test_legacy_platform', $this->stripeApi->authorizationFor(1));
    }

    // ------------------------------------------------------------------
    // PaymentIntent resume after 3D Secure (same account, same checkout)
    // ------------------------------------------------------------------

    public function test_resumed_intent_is_read_and_confirmed_on_the_same_connected_account(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_3ds', $this->intentPayload('pi_3ds', 'requires_confirmation'))
            ->on('POST', '/v1/payment_intents/pi_3ds/confirm', $this->intentPayload('pi_3ds', 'requires_capture'));
        Stripe::setApiKey('sk_test_connect_platform');

        $intent = app(StripeConnectedPaymentService::class)->resumePaymentIntent('pi_3ds', [
            'amount' => 2500, 'currency' => 'GBP', 'paymentMethodId' => 'pm_card', 'storeId' => self::STORE_ID,
        ], ['stripe_account' => 'acct_gb']);

        $this->assertSame('requires_capture', $intent->status);
        $this->assertCount(2, $this->stripeApi->requests);
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor(0));
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor(1));
    }

    /**
     * @dataProvider mismatchedIntents
     */
    public function test_resumed_intent_must_match_this_checkout(array $override, array $expected): void
    {
        $this->stripeApi->on('GET', '/v1/payment_intents/pi_3ds', array_replace_recursive(
            $this->intentPayload('pi_3ds', 'requires_confirmation'),
            $override
        ));
        Stripe::setApiKey('sk_test_connect_platform');

        $this->expectException(StripePaymentIntentMismatchException::class);
        app(StripeConnectedPaymentService::class)->resumePaymentIntent('pi_3ds', array_merge([
            'amount' => 2500, 'currency' => 'GBP', 'paymentMethodId' => 'pm_card', 'storeId' => self::STORE_ID,
        ], $expected), ['stripe_account' => 'acct_gb']);
    }

    public static function mismatchedIntents(): array
    {
        return [
            'different amount' => [['amount' => 9999], []],
            'different currency' => [['currency' => 'eur'], []],
            'different payment method' => [['payment_method' => 'pm_other'], []],
            'other store' => [['metadata' => ['store_id' => '999']], []],
            'no store binding' => [['metadata' => ['store_id' => null]], []],
        ];
    }

    public function test_intent_owned_by_another_account_is_not_resumed(): void
    {
        // Not registered: the fake answers resource_missing, as Stripe does
        // for an intent that belongs to a different account.
        Stripe::setApiKey('sk_test_connect_platform');

        $this->expectException(StripePaymentIntentMismatchException::class);
        app(StripeConnectedPaymentService::class)->resumePaymentIntent('pi_elsewhere', [
            'amount' => 2500, 'currency' => 'GBP', 'paymentMethodId' => 'pm_card', 'storeId' => self::STORE_ID,
        ], ['stripe_account' => 'acct_gb']);
    }

    // ------------------------------------------------------------------
    // Capture / refund use the payment's saved account context
    // ------------------------------------------------------------------

    public function test_capture_context_comes_from_the_payment_snapshot_not_current_settings(): void
    {
        $this->connect('GBP', 'acct_original_gbp');
        $payment = $this->payment('pi_snapshot', 'acct_original_gbp', 'GBP');
        $options = $this->connectedStripeOptions($payment);
        $this->assertSame(['stripe_account' => 'acct_original_gbp'], $options);

        // Reconnecting GBP to a new account must not move the old payment.
        DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_original_gbp')->update(['is_active' => false]);
        StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->update([
            'stripe_account_id' => 'acct_new_gbp',
            'credentials' => encrypt(json_encode(['stripe_user_id' => 'acct_new_gbp', 'access_token' => 'x', 'livemode' => false]), false),
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => 1, 'currency' => 'GBP', 'stripe_account_id' => 'acct_new_gbp',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(['stripe_account' => 'acct_original_gbp'], $this->connectedStripeOptions($payment->fresh()));
        $this->assertSame('sk_test_connect_platform', Stripe::getApiKey());
    }

    public function test_historical_platform_payment_is_captured_on_the_platform_account_in_legacy_mode(): void
    {
        config(['services.stripe.connect.connect_enabled' => false]);
        $payment = $this->payment('pi_legacy', null, 'USD');

        $this->assertSame([], $this->connectedStripeOptions($payment));
        $this->assertSame('sk_test_legacy_platform', Stripe::getApiKey());
    }

    // ------------------------------------------------------------------
    // Webhooks: signatures, idempotency, refunds, revocation
    // ------------------------------------------------------------------

    public function test_platform_webhook_rejects_an_invalid_signature(): void
    {
        $payload = json_encode($this->event('evt_bad', 'payment_intent.succeeded', $this->intentPayload('pi_x', 'succeeded')));

        $this->call('POST', '/api/stripe/webhook/' . self::STORE_HASH . '/test', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't=' . time() . ',v1=' . str_repeat('0', 64),
        ], $payload)->assertStatus(400);
    }

    public function test_platform_webhook_applies_an_event_once_even_when_redelivered(): void
    {
        $payment = $this->payment('pi_once', null, 'USD', status: 'authorized');
        $event = $this->event('evt_once', 'payment_intent.succeeded', $this->intentPayload('pi_once', 'succeeded'));

        $this->platformWebhook($event)->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame('completed', $payment->fresh()->payment_status);
        $this->assertSame('Awaiting Fulfillment', $payment->order->fresh()->status);
        $timelineCount = DB::connection('tenant')->table('order_timelines')->count();

        // Same event again: acknowledged without being re-applied.
        $payment->order->update(['status' => 'Shipped']);
        $this->platformWebhook($event)->assertOk()->assertJsonPath('message', 'Event already processed.');
        $this->assertSame('Shipped', $payment->order->fresh()->status);
        $this->assertSame($timelineCount, DB::connection('tenant')->table('order_timelines')->count());
        $this->assertSame(1, DB::connection('tenant')->table('stripe_webhook_events')->where('event_id', 'evt_once')->count());
    }

    public function test_platform_webhook_records_full_refund_and_ignores_status_for_partial_refund(): void
    {
        $partial = $this->payment('pi_partial', null, 'USD', status: 'completed');
        $full = $this->payment('pi_full', null, 'USD', status: 'completed');

        $this->platformWebhook($this->event('evt_partial', 'charge.refunded', $this->chargePayload('pi_partial', 500, false)))->assertOk();
        $this->platformWebhook($this->event('evt_full', 'charge.refunded', $this->chargePayload('pi_full', 2500, true)))->assertOk();

        $this->assertSame('completed', $partial->fresh()->payment_status);
        $this->assertSame('refunded', $full->fresh()->payment_status);
        $this->assertSame('Refunded', $full->order->fresh()->status);
        $this->assertTrue(DB::connection('tenant')->table('order_timelines')
            ->where('order_id', $partial->order_id)->where('event_type', 'payment_partially_refunded')->exists());
    }

    public function test_platform_webhook_acknowledges_unknown_charge_but_retries_unknown_intent_events(): void
    {
        $this->platformWebhook($this->event('evt_unknown_charge', 'charge.refunded', $this->chargePayload('pi_missing', 100, true)))
            ->assertOk();
        $this->platformWebhook($this->event('evt_unknown_intent', 'payment_intent.succeeded', $this->intentPayload('pi_missing', 'succeeded')))
            ->assertStatus(500);
        $this->platformWebhook($this->event('evt_unknown_auth', 'payment_intent.amount_capturable_updated', $this->intentPayload('pi_missing', 'requires_capture')))
            ->assertStatus(500);

        // Rolled-back checkouts (declines, abandoned 3D Secure, released
        // holds) have no payment row by design: acknowledge, do not retry.
        foreach (['payment_intent.payment_failed', 'payment_intent.canceled', 'payment_intent.requires_action'] as $i => $type) {
            $this->platformWebhook($this->event('evt_rolled_back_' . $i, $type, $this->intentPayload('pi_missing', 'canceled')))
                ->assertOk();
        }
    }

    public function test_refresh_command_is_a_dry_run_unless_applied(): void
    {
        $this->connect('GBP', 'acct_gb');
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', true))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp']]);

        $this->artisan('stripe:refresh-account-status', ['--store' => 1, '--only-missing' => true])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('GBP acct_gb (sandbox): available')
            ->assertSuccessful();
        $this->assertNull(StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status);

        $this->artisan('stripe:refresh-account-status', ['--store' => 1, '--apply' => true])->assertSuccessful();
        $status = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status;
        $this->assertTrue($status['chargesEnabled']);
        $this->assertSame(['GBP'], $status['supportedCurrencies']);
        // Read-only against Stripe.
        $this->assertSame(['GET'], array_values(array_unique(array_column($this->stripeApi->requests, 'method'))));
    }

    public function test_connect_webhook_refund_is_applied_only_for_the_payments_own_account(): void
    {
        $this->connect('GBP', 'acct_gb');
        $this->connect('EUR', 'acct_eu');
        $payment = $this->payment('pi_gbp', 'acct_gb', 'GBP', status: 'completed');

        // A refund event from a different connected account of the same
        // store must not touch this payment.
        $this->connectWebhook($this->event('evt_wrong', 'charge.refunded', $this->chargePayload('pi_gbp', 2500, true), 'acct_eu'))->assertOk();
        $this->assertSame('completed', $payment->fresh()->payment_status);

        $this->connectWebhook($this->event('evt_right', 'charge.refunded', $this->chargePayload('pi_gbp', 2500, true), 'acct_gb'))->assertOk();
        $this->assertSame('refunded', $payment->fresh()->payment_status);

        // Redelivery of the ignored event stays a no-op.
        $this->connectWebhook($this->event('evt_wrong', 'charge.refunded', $this->chargePayload('pi_gbp', 2500, true), 'acct_eu'))
            ->assertOk()->assertJsonPath('duplicate', true);
    }

    public function test_connect_webhook_revocation_closes_only_that_accounts_connections_and_keeps_history(): void
    {
        $this->connect('GBP', 'acct_gb');
        $this->connect('EUR', 'acct_eu');
        $payment = $this->payment('pi_hist', 'acct_gb', 'GBP', status: 'completed');

        $this->connectWebhook($this->event('evt_revoke', 'account.application.deauthorized', [
            'id' => 'ca_test_platform', 'object' => 'application',
        ], 'acct_gb'))->assertOk();

        $gbp = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first();
        $eur = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('EUR')->first();
        $this->assertFalse($gbp->is_connected);
        $this->assertNull($gbp->credentials);
        $this->assertTrue($eur->is_connected);
        $this->assertFalse((bool) DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_gb')->value('is_active'));
        $this->assertTrue((bool) DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_eu')->value('is_active'));
        // Historical payment keeps its account snapshot for refunds/audit.
        $this->assertSame('acct_gb', $payment->fresh()->stripe_account_id);

        $this->expectException(StripeAccountUnavailableException::class);
        app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'GBP');
    }

    public function test_connect_webhook_account_updated_refreshes_capabilities(): void
    {
        $this->connect('GBP', 'acct_gb', status: ['chargesEnabled' => true, 'cardPayments' => 'active', 'country' => 'GB', 'supportedCurrencies' => ['GBP']]);

        $this->connectWebhook($this->event('evt_upd', 'account.updated', $this->accountPayload('acct_gb', 'GB', false), 'acct_gb'))->assertOk();

        $status = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status;
        $this->assertFalse($status['chargesEnabled']);
        // Same country: CountrySpec currencies are retained.
        $this->assertSame(['GBP'], $status['supportedCurrencies']);
    }

    public function test_connect_webhook_accepts_the_live_endpoint_secret_and_rejects_unknown_ones(): void
    {
        config(['services.stripe.connect.live_webhook_secret' => 'whsec_live_connect']);
        $this->connect('GBP', 'acct_gb');
        $payload = json_encode($this->event('evt_live_secret', 'account.updated', $this->accountPayload('acct_gb', 'GB', true), 'acct_gb'));

        foreach (['whsec_live_connect' => 200, 'whsec_someone_else' => 400] as $secret => $expected) {
            $timestamp = time();
            $this->call('POST', '/api/stripe/connect/webhook', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret),
            ], $payload)->assertStatus($expected);
        }
    }

    public function test_webhook_for_another_stores_account_cannot_change_this_store(): void
    {
        $this->connect('GBP', 'acct_gb');
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => 2, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $payment = $this->payment('pi_mine', 'acct_gb', 'GBP', status: 'completed');

        $this->connectWebhook($this->event('evt_cross', 'charge.refunded', $this->chargePayload('pi_mine', 2500, true), 'acct_other_store'))->assertOk();

        $this->assertSame('completed', $payment->fresh()->payment_status);
    }

    public function test_ledger_releases_a_failed_claim_so_stripe_can_redeliver(): void
    {
        $ledger = app(StripeWebhookEventLedger::class);
        $event = (object) ['id' => 'evt_ledger', 'type' => 'payment_intent.succeeded', 'livemode' => false];

        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $ledger->claim(self::STORE_ID, $event, 'platform'));
        $this->assertSame(StripeWebhookEventLedger::IN_PROGRESS, $ledger->claim(self::STORE_ID, $event, 'platform'));
        $ledger->release(self::STORE_ID, 'evt_ledger');
        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $ledger->claim(self::STORE_ID, $event, 'platform'));
        $ledger->markProcessed(self::STORE_ID, 'evt_ledger');
        $this->assertSame(StripeWebhookEventLedger::DUPLICATE, $ledger->claim(self::STORE_ID, $event, 'platform'));
        // Event ids are scoped per store.
        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $ledger->claim(self::OTHER_STORE_ID, $event, 'platform'));
    }

    // ------------------------------------------------------------------
    // Dashboard connection overview
    // ------------------------------------------------------------------

    public function test_dashboard_overview_lists_each_currency_with_its_own_account_and_never_credentials(): void
    {
        $this->currency('JPY', transactional: false);
        $this->connect('GBP', 'acct_gb', status: ['chargesEnabled' => true, 'cardPayments' => 'active', 'supportedCurrencies' => ['GBP']]);
        $this->connect('EUR', 'acct_eu', livemode: true, status: ['chargesEnabled' => false]);

        $response = $this->dashboardCall('currencies');
        $data = $response->getData(true)['data'];
        $byCurrency = collect($data['currencies'])->keyBy('currency');

        $this->assertSame('connect', $data['paymentAccountMode']);
        $this->assertNull($data['platformPublishableKey']);
        $this->assertSame('pk_test_connect_platform', $byCurrency['GBP']['stripe']['publishableKey']);
        $this->assertSame('pk_live_connect_platform', $byCurrency['EUR']['stripe']['publishableKey']);
        $this->assertNull($byCurrency['USD']['stripe']['publishableKey']);
        $this->assertSame('acct_gb', $byCurrency['GBP']['stripe']['accountId']);
        $this->assertTrue($byCurrency['GBP']['stripe']['available']);
        $this->assertSame('acct_eu', $byCurrency['EUR']['stripe']['accountId']);
        $this->assertSame('live', $byCurrency['EUR']['stripe']['environment']);
        $this->assertSame('charges_disabled', $byCurrency['EUR']['stripe']['unavailableReason']);
        $this->assertFalse($byCurrency['USD']['stripe']['connected']);
        $this->assertSame('not_connected', $byCurrency['USD']['stripe']['unavailableReason']);
        $this->assertFalse($byCurrency['JPY']['stripe']['canConnect']);
        $this->assertStringNotContainsString('sk_access', $response->getContent());
        $this->assertStringNotContainsString('access_token', $response->getContent());
    }

    public function test_dashboard_overview_reports_platform_mode_when_connect_is_disabled(): void
    {
        config(['services.stripe.connect.connect_enabled' => false]);

        $data = $this->dashboardCall('currencies')->getData(true)['data'];

        $this->assertSame('platform', $data['paymentAccountMode']);
        $this->assertFalse($data['connectEnabled']);
        $this->assertSame('pk_test_legacy_platform', $data['platformPublishableKey']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function buildSchema(): void
    {
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('provisioning_status')->default('active');
            $table->string('name')->nullable();
            $table->string('base_url')->nullable();
            $table->string('stripe_account_id')->nullable();
            $table->boolean('stripe_livemode')->nullable();
            $table->timestamp('stripe_connected_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
        Schema::connection('central')->create('stripe_currency_accounts', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->char('currency', 3);
            $table->string('stripe_account_id')->unique(); $table->string('connection_type')->default('standard');
            $table->boolean('livemode')->default(false); $table->boolean('is_active')->default(true);
            $table->timestamp('connected_at')->nullable(); $table->timestamps();
        });
        DB::connection('central')->table('stores')->insert([
            ['id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID],
            ['id' => 2, 'store_hash' => self::OTHER_STORE_HASH, 'legacy_store_id' => self::OTHER_STORE_ID],
        ]);

        $tenant = Schema::connection('tenant');
        $tenant->create('store_payment_methods', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->string('method_code'); $table->string('category');
            $table->string('display_name'); $table->boolean('is_enabled')->default(false); $table->boolean('is_configured')->default(false);
            $table->json('available_countries')->nullable(); $table->json('available_currencies')->nullable();
            $table->json('configuration')->nullable(); $table->text('credentials')->nullable(); $table->timestamps();
        });
        $tenant->create('store_payment_method_providers', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->string('method_code'); $table->string('provider_code');
            $table->boolean('is_enabled')->default(false); $table->boolean('is_available')->default(false);
            $table->json('configuration')->nullable(); $table->timestamps();
        });
        $tenant->create('currencies', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->char('code', 3); $table->string('name')->nullable();
            $table->boolean('enabled')->default(true); $table->boolean('is_default')->default(false);
            $table->boolean('is_transactional')->default(false);
        });
        $tenant->create('store_stripe_currency_connections', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->char('currency', 3);
            $table->string('stripe_account_id')->nullable(); $table->string('connection_type')->default('standard');
            $table->boolean('livemode')->nullable(); $table->boolean('is_connected')->default(false);
            $table->boolean('is_enabled')->default(false); $table->boolean('is_configured')->default(false);
            $table->json('configuration')->nullable(); $table->json('available_countries')->nullable();
            $table->longText('credentials')->nullable(); $table->timestamp('connected_at')->nullable(); $table->timestamps();
            $table->unique(['store_id', 'currency']);
        });
        $tenant->create('orders', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->string('status')->nullable();
            $table->string('currency_code')->nullable(); $table->json('billing_address')->nullable();
            $table->timestamps(); $table->softDeletes();
        });
        $tenant->create('payments', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('order_id'); $table->string('stripe_session_id')->nullable();
            $table->string('stripe_account_id')->nullable(); $table->boolean('stripe_livemode')->nullable();
            $table->char('stripe_currency', 3)->nullable(); $table->string('payment_status')->default('authorized');
            $table->decimal('amount', 12, 2)->default(0); $table->timestamps();
        });
        $tenant->create('order_timelines', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('order_id'); $table->unsignedBigInteger('store_id');
            $table->string('event_type'); $table->string('title'); $table->json('details')->nullable();
            $table->string('icon')->nullable(); $table->timestamps();
        });
        $tenant->create('store_stripe_webhook_endpoints', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id'); $table->string('environment', 10);
            $table->string('stripe_endpoint_id')->nullable(); $table->text('endpoint_url')->nullable();
            $table->text('signing_secret')->nullable(); $table->boolean('is_enabled')->default(true);
            $table->timestamp('last_event_at')->nullable(); $table->string('last_event_type')->nullable();
            $table->string('last_event_status')->nullable(); $table->text('last_error')->nullable(); $table->timestamps();
        });

        $this->currency('USD', transactional: true, default: true);
        $this->currency('GBP', transactional: true);
        $this->currency('EUR', transactional: true);
    }

    private function currency(string $code, bool $transactional, bool $default = false): void
    {
        DB::connection('tenant')->table('currencies')->updateOrInsert(
            ['store_id' => self::STORE_ID, 'code' => $code],
            ['name' => $code, 'enabled' => true, 'is_default' => $default, 'is_transactional' => $transactional]
        );
    }

    private function stripeMethod(array $credentials = []): void
    {
        DB::connection('tenant')->table('store_payment_methods')->updateOrInsert(
            ['store_id' => self::STORE_ID, 'method_code' => 'stripe'],
            [
                'category' => 'online', 'display_name' => 'Stripe', 'is_enabled' => true, 'is_configured' => true,
                'available_currencies' => json_encode(['*']), 'configuration' => json_encode([]),
                'credentials' => $credentials ? encrypt(json_encode($credentials), false) : null,
            ]
        );
    }

    private function connect(string $currency, string $accountId, bool $livemode = false, ?array $status = null): void
    {
        $this->stripeMethod();
        StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $accountId,
            'connection_type' => 'standard', 'livemode' => $livemode, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true,
            'configuration' => ['payment_methods' => ['card' => true], 'transaction_type' => 'authorize_only'],
            'account_status' => $status,
            'credentials' => ['stripe_user_id' => $accountId, 'access_token' => 'sk_access', 'livemode' => $livemode],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => 1, 'currency' => $currency, 'stripe_account_id' => $accountId,
            'connection_type' => 'standard', 'livemode' => $livemode, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function stripeSettingsActive(): void
    {
        $resolver = Mockery::mock(StripePaymentSettingsResolver::class);
        $resolver->shouldReceive('resolve')->andReturn([
            'active' => true,
            'settings' => ['paymentMethods' => ['card' => true]],
        ]);
        $this->app->instance(StripePaymentSettingsResolver::class, $resolver);
    }

    private function payment(string $intentId, ?string $accountId, string $currency, string $status = 'authorized'): Payment
    {
        $orderId = DB::connection('tenant')->table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'status' => 'Awaiting Payment', 'currency_code' => $currency,
        ]);

        return Payment::create([
            'order_id' => $orderId, 'stripe_session_id' => $intentId, 'payment_status' => $status,
            'stripe_account_id' => $accountId, 'stripe_livemode' => false, 'stripe_currency' => $currency,
            'amount' => 25,
        ]);
    }

    private function storeRequest(): Request
    {
        $request = Request::create('/api/web/orders/place-order', 'POST');
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->first());

        return $request;
    }

    private function connectedStripeOptions(Payment $payment): array
    {
        $controller = app(\App\Http\Controllers\api\Web\StripePaymentController::class);
        $method = new \ReflectionMethod($controller, 'connectedStripeOptions');

        return $method->invoke($controller, $this->storeRequest(), null, $payment);
    }

    private function dashboardCall(string $action)
    {
        $request = $this->storeRequest();
        $this->app->instance('request', $request);

        return app(StripeConnectController::class)->{$action}($request);
    }

    private function cacheState(string $state, string $environment, string $currency): void
    {
        Cache::put('stripe_connect_state:' . hash('sha256', $state), [
            'store_hash' => self::STORE_HASH, 'environment' => $environment,
            'currency' => $currency, 'created_at' => now()->timestamp,
        ], now()->addMinutes(10));
    }

    private function event(string $id, string $type, array $object, ?string $account = null): array
    {
        return array_filter([
            'id' => $id, 'object' => 'event', 'type' => $type, 'livemode' => false,
            'account' => $account, 'data' => ['object' => $object],
        ], fn ($value) => $value !== null);
    }

    private function platformWebhook(array $event)
    {
        return $this->signedPost('/api/stripe/webhook/' . self::STORE_HASH . '/test', $event);
    }

    private function connectWebhook(array $event)
    {
        return $this->signedPost('/api/stripe/connect/webhook', $event);
    }

    private function signedPost(string $uri, array $event)
    {
        $payload = json_encode($event);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, self::WEBHOOK_SECRET);

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . $signature,
        ], $payload);
    }

    private function accountPayload(string $id, string $country, bool $chargesEnabled): array
    {
        return [
            'id' => $id, 'object' => 'account', 'country' => $country, 'default_currency' => strtolower($country === 'GB' ? 'gbp' : 'usd'),
            'charges_enabled' => $chargesEnabled, 'details_submitted' => true,
            'capabilities' => ['card_payments' => $chargesEnabled ? 'active' : 'inactive'],
        ];
    }

    private function intentPayload(string $id, string $status): array
    {
        return [
            'id' => $id, 'object' => 'payment_intent', 'status' => $status, 'amount' => 2500,
            'currency' => 'gbp', 'payment_method' => 'pm_card', 'livemode' => false,
            'metadata' => ['store_id' => (string) self::STORE_ID],
        ];
    }

    private function chargePayload(string $intentId, int $amountRefunded, bool $refunded): array
    {
        return [
            'id' => 'ch_' . $intentId, 'object' => 'charge', 'payment_intent' => $intentId, 'amount' => 2500,
            'amount_refunded' => $amountRefunded, 'refunded' => $refunded, 'currency' => 'usd', 'livemode' => false,
        ];
    }
}
