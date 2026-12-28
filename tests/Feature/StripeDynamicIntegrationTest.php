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
    private const OVERLAP_HASH = 'store-overlapstore';
    private const NO_LEGACY_HASH = 'store-nolegacystor';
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
            '2026_12_02_000001_add_claim_token_to_stripe_webhook_events.php',
        ] as $migration) {
            (require database_path('migrations/tenant/' . $migration))->up();
        }
        $this->storeCurrencyUniqueMigration()->up();

        $stores = [
            self::STORE_HASH => DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->first(),
            self::OTHER_STORE_HASH => DB::connection('central')->table('stores')->where('store_hash', self::OTHER_STORE_HASH)->first(),
        ];
        $tenantResolver = Mockery::mock(TenantCredentialResolver::class);
        $tenantResolver->shouldReceive('connectByStoreHash')->andReturnUsing(fn ($hash) => $stores[$hash] ?? null);
        $tenantResolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        // One shared test database stands in for every store's tenant: the
        // after-response eligibility check "connects" its store's tenant.
        $tenantResolver->shouldReceive('runForStoreId')->zeroOrMoreTimes()
            ->andReturnUsing(fn (int $storeId, callable $callback) => $callback((object) ['legacy_store_id' => $storeId]));
        $this->app->instance(TenantCredentialResolver::class, $tenantResolver);

        $this->stripeApi = new FakeStripeHttpClient();
        ApiRequestor::setHttpClient($this->stripeApi);
        // No test may reach Stripe over HTTP (OAuth token, deauthorize, ...).
        Http::preventStrayRequests();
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
        // Strict account checks (sandbox platform fallback off).
        config(['services.stripe.connect.sandbox_platform_fallback' => false]);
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
        // The reconnect replaces the currency's single record in both tables.
        app(\App\Services\StripeCurrencyConnectionService::class)->connect(self::STORE_ID, 'GBP', $this->oauth('acct_new_gbp'));
        $this->assertSame('acct_new_gbp', DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'GBP')->value('stripe_account_id'));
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
        $intent = $this->intentPayload('pi_once', 'succeeded');
        $intent['currency'] = 'usd';
        $event = $this->event('evt_once', 'payment_intent.succeeded', $intent);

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

    // ------------------------------------------------- ECOMAPI-14 state guards

    public function test_late_success_never_reopens_a_refunded_payment_or_moves_a_shipped_order(): void
    {
        $refunded = $this->payment('pi_late_refunded', null, 'USD', status: 'refunded');
        $refunded->order->update(['status' => 'Refunded']);
        $shipped = $this->payment('pi_late_shipped', null, 'USD', status: 'authorized');
        $shipped->order->update(['status' => 'Shipped']);

        foreach (['pi_late_refunded' => 'evt_late_1', 'pi_late_shipped' => 'evt_late_2'] as $intentId => $eventId) {
            $intent = $this->intentPayload($intentId, 'succeeded');
            $intent['currency'] = 'usd';
            $this->platformWebhook($this->event($eventId, 'payment_intent.succeeded', $intent))->assertOk();
        }

        $this->assertSame('refunded', $refunded->fresh()->payment_status);
        $this->assertSame('Refunded', $refunded->order->fresh()->status);
        $this->assertSame('completed', $shipped->fresh()->payment_status);
        $this->assertSame('Shipped', $shipped->order->fresh()->status);
    }

    public function test_late_failure_never_overwrites_a_refunded_payment(): void
    {
        $payment = $this->payment('pi_late_fail', null, 'USD', status: 'refunded');
        $payment->order->update(['status' => 'Refunded']);
        $intent = $this->intentPayload('pi_late_fail', 'requires_payment_method');
        $intent['currency'] = 'usd';

        $this->platformWebhook($this->event('evt_late_fail', 'payment_intent.payment_failed', $intent))->assertOk();

        $this->assertSame('refunded', $payment->fresh()->payment_status);
        $this->assertSame('Refunded', $payment->order->fresh()->status);
    }

    public function test_an_intent_in_another_currency_is_not_applied(): void
    {
        $payment = $this->payment('pi_currency', null, 'USD', status: 'authorized');
        $intent = $this->intentPayload('pi_currency', 'succeeded'); // gbp

        $this->platformWebhook($this->event('evt_currency', 'payment_intent.succeeded', $intent))->assertOk();

        $this->assertSame('authorized', $payment->fresh()->payment_status);
    }

    public function test_unknown_intents_of_other_stores_or_old_events_are_acknowledged_not_retried(): void
    {
        $foreign = $this->intentPayload('pi_foreign', 'succeeded');
        $foreign['metadata'] = ['store_id' => '999'];
        $this->platformWebhook($this->event('evt_foreign', 'payment_intent.succeeded', $foreign))->assertOk();

        $old = $this->event('evt_old', 'payment_intent.succeeded', $this->intentPayload('pi_old', 'succeeded'));
        $old['created'] = now()->subHours(3)->timestamp;
        $this->platformWebhook($old)->assertOk();

        $express = $this->intentPayload('pi_express', 'succeeded');
        $express['metadata']['checkout_type'] = 'express_checkout';
        $this->platformWebhook($this->event('evt_express', 'payment_intent.succeeded', $express))->assertOk();
    }

    public function test_refresh_command_is_a_dry_run_unless_applied(): void
    {
        $this->connect('GBP', 'acct_gb');
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', true))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp']]);

        $this->artisan('stripe:refresh-account-status', ['--store-hash' => self::STORE_HASH, '--only-missing' => true])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('GBP acct_gb (sandbox): available')
            ->assertSuccessful();
        $this->assertNull(StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status);

        $this->artisan('stripe:refresh-account-status', ['--store-hash' => self::STORE_HASH, '--apply' => true])->assertSuccessful();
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

        $eur = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('EUR')->first();
        $this->assertNull(StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first());
        $this->assertTrue($eur->is_connected);
        $this->assertFalse(DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_gb')->exists());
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

    /**
     * Eligibility of every payment option is re-checked automatically, after
     * the response, when the merchant changes the settings or Stripe reports
     * an account change - only for the connection of that environment.
     */
    public function test_settings_changes_and_account_updates_schedule_an_eligibility_check(): void
    {
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\RefreshStripeWalletEligibility::class]);
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        // The live connection of the same standard account (same acct_ ID).
        StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => 'EUR', 'stripe_account_id' => 'acct_gb',
            'connection_type' => 'standard', 'livemode' => true, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true,
            'configuration' => ['payment_methods' => ['card' => true], 'transaction_type' => 'authorize_only'],
            'account_status' => $this->chargeable('EUR'),
            'credentials' => ['stripe_user_id' => 'acct_gb', 'access_token' => 'sk_access_live', 'livemode' => true],
        ]);
        $jobs = fn (string $currency, string $environment) => \Illuminate\Support\Facades\Bus::dispatchedAfterResponse(
            \App\Jobs\RefreshStripeWalletEligibility::class,
            fn ($job) => $job->storeId === self::STORE_ID && $job->currency === $currency
                && $job->stripeAccountId === 'acct_gb' && $job->environment === $environment && $job->onlyIfStale === false
        )->count();

        // account.updated (test mode): the sandbox connection only.
        $this->connectWebhook($this->event('evt_caps', 'account.updated', $this->accountPayload('acct_gb', 'GB', false), 'acct_gb'))->assertOk();
        $this->assertSame([1, 0], [$jobs('GBP', 'sandbox'), $jobs('EUR', 'live')]);
        $charges = fn (string $currency) => StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->first()->account_status['chargesEnabled'];
        $this->assertSame([false, true], [$charges('GBP'), $charges('EUR')], 'A test-mode event never changes the live connection.');

        // A second change seconds later is never throttled away: checked again.
        $this->connectWebhook($this->event('evt_caps_2', 'account.updated', $this->accountPayload('acct_gb', 'GB', true), 'acct_gb'))->assertOk();
        $this->assertSame(2, $jobs('GBP', 'sandbox'));
        // The redelivered event is a duplicate: applied (and checked) once.
        $this->connectWebhook($this->event('evt_caps_2', 'account.updated', $this->accountPayload('acct_gb', 'GB', true), 'acct_gb'))->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(2, $jobs('GBP', 'sandbox'));

        // A capability changed (capability.updated): checked again, sandbox only.
        $this->connectWebhook($this->event('evt_cap_link', 'capability.updated', [
            'id' => 'link_payments', 'object' => 'capability', 'account' => 'acct_gb', 'status' => 'active', 'requested' => true,
        ], 'acct_gb'))->assertOk();
        $this->assertSame([3, 0], [$jobs('GBP', 'sandbox'), $jobs('EUR', 'live')]);

        // Settings saved for the currency right away: checked again, now
        // before the response (no check is left for after it).
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethods' => ['googlePay' => true]]])->assertOk();
        $this->assertSame([3, 0], [$jobs('GBP', 'sandbox'), $jobs('EUR', 'live')]);
        $this->assertContains('/v1/accounts/acct_gb', array_column($this->stripeApi->requests, 'path'));
    }

    /**
     * One platform Connect endpoint serves every store and currency: each
     * account.updated is routed through stripe_currency_accounts to its own
     * store and currency connection, and only that account is re-checked.
     */
    public function test_connect_webhook_updates_and_refreshes_only_the_events_own_store_and_currency_account(): void
    {
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\RefreshStripeWalletEligibility::class]);
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        $this->connect('USD', 'acct_us', status: $this->chargeable('USD'));
        StoreStripeCurrencyConnection::create([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true, 'configuration' => [],
            'account_status' => $this->chargeable('GBP'),
            'credentials' => ['stripe_user_id' => 'acct_other_store', 'access_token' => 'sk_other', 'livemode' => false],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $charges = fn (int $storeId, string $currency) => StoreStripeCurrencyConnection::forStore($storeId)->forCurrency($currency)->first()->account_status['chargesEnabled'];
        $jobs = fn () => \Illuminate\Support\Facades\Bus::dispatchedAfterResponse(\App\Jobs\RefreshStripeWalletEligibility::class)
            ->map(fn ($job) => [$job->storeId, $job->currency, $job->stripeAccountId, $job->environment])->values()->all();

        // This store's USD account: only its USD connection, only its refresh.
        $this->connectWebhook($this->event('evt_us_caps', 'account.updated', $this->accountPayload('acct_us', 'US', false), 'acct_us'))->assertOk();
        $this->assertSame([false, true, true], [$charges(self::STORE_ID, 'USD'), $charges(self::STORE_ID, 'GBP'), $charges(self::OTHER_STORE_ID, 'GBP')]);
        $this->assertSame([[self::STORE_ID, 'USD', 'acct_us', 'sandbox']], $jobs());

        // Another store's account: that store only.
        $this->connectWebhook($this->event('evt_other_caps', 'account.updated', $this->accountPayload('acct_other_store', 'GB', false), 'acct_other_store'))->assertOk();
        $this->assertSame([false, true, false], [$charges(self::STORE_ID, 'USD'), $charges(self::STORE_ID, 'GBP'), $charges(self::OTHER_STORE_ID, 'GBP')]);
        $this->assertSame([[self::STORE_ID, 'USD', 'acct_us', 'sandbox'], [self::OTHER_STORE_ID, 'GBP', 'acct_other_store', 'sandbox']], $jobs());

        // An account no store has connected changes nothing.
        $this->connectWebhook($this->event('evt_unknown', 'account.updated', $this->accountPayload('acct_unknown', 'GB', false), 'acct_unknown'))->assertOk();
        $this->assertSame([true], [$charges(self::STORE_ID, 'GBP')]);
        $this->assertCount(2, $jobs());
    }

    /**
     * Test and live Connect endpoints have their own signing secrets. Stripe
     * also delivers test-mode events to the live endpoint, so the event's
     * livemode decides the environment: applied only to a connection of
     * that environment, acknowledged (not retried) otherwise. The same event
     * delivered to both endpoints is applied once.
     */
    public function test_connect_webhook_secrets_environments_and_duplicate_deliveries(): void
    {
        config(['services.stripe.connect.live_webhook_secret' => 'whsec_live_connect']);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\RefreshStripeWalletEligibility::class]);
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        $charges = fn () => StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status['chargesEnabled'];
        $send = function (array $event, string $secret) {
            $payload = json_encode($event);
            $timestamp = time();

            return $this->call('POST', '/api/stripe/connect/webhook', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret),
            ], $payload);
        };
        $testEvent = $this->event('evt_test_caps', 'account.updated', $this->accountPayload('acct_gb', 'GB', false), 'acct_gb');
        $liveEvent = array_replace($this->event('evt_live_caps', 'account.updated', $this->accountPayload('acct_gb', 'GB', true), 'acct_gb'), ['livemode' => true]);

        // A test-mode event through the live endpoint applies to the sandbox connection.
        $send($testEvent, 'whsec_live_connect')->assertOk()->assertJsonMissingPath('ignored');
        $this->assertFalse($charges());
        // The same event through the test endpoint: a duplicate, applied once.
        $send($testEvent, self::WEBHOOK_SECRET)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertCount(1, \Illuminate\Support\Facades\Bus::dispatchedAfterResponse(\App\Jobs\RefreshStripeWalletEligibility::class));

        // A live event is never signed by the test-mode endpoint.
        $send($liveEvent, self::WEBHOOK_SECRET)->assertStatus(400);
        // A live event for a sandbox-only connection: acknowledged, not applied.
        $send($liveEvent, 'whsec_live_connect')->assertOk()->assertJsonPath('ignored', 'environment_mismatch');
        $this->assertFalse($charges());
        $this->assertCount(1, \Illuminate\Support\Facades\Bus::dispatchedAfterResponse(\App\Jobs\RefreshStripeWalletEligibility::class));
    }

    /** A store-wide (pre-registry) account claimed by two stores is applied to neither. */
    public function test_connect_webhook_never_guesses_between_stores_sharing_an_account(): void
    {
        DB::connection('central')->table('stores')->whereIn('store_hash', [self::STORE_HASH, self::OTHER_STORE_HASH])
            ->update(['stripe_account_id' => 'acct_shared_legacy', 'stripe_livemode' => false]);

        $this->connectWebhook($this->event('evt_shared', 'account.application.deauthorized', ['id' => 'ca_1', 'object' => 'application'], 'acct_shared_legacy'))
            ->assertOk()->assertJsonPath('ignored', 'ambiguous_account');
        $this->assertSame(2, DB::connection('central')->table('stores')->where('stripe_account_id', 'acct_shared_legacy')->count());
    }

    /**
     * Legacy single-account stores keep working for their default currency,
     * but an account registered to a currency in stripe_currency_accounts is
     * never reused as the store-wide account for another currency.
     */
    public function test_legacy_store_account_is_used_only_while_no_currency_mapping_owns_it(): void
    {
        $this->currency('USD', true, true);
        $this->stripeMethod(['stripe_user_id' => 'acct_legacy', 'access_token' => 'sk_legacy', 'livemode' => false]);
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)
            ->update(['stripe_account_id' => 'acct_legacy', 'stripe_livemode' => false]);
        $resolver = app(\App\Services\StripeCurrencyConnectionResolver::class);

        $legacy = $resolver->resolve(self::STORE_ID, 'USD');
        $this->assertSame(['acct_legacy', true], [$legacy['stripeAccountId'], $legacy['legacy']]);
        $this->assertNull($resolver->resolve(self::STORE_ID, 'GBP'), 'Never for a non-default currency.');

        // The account is now registered to GBP: USD has no account of its own.
        StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_legacy',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true, 'configuration' => [],
            'credentials' => ['stripe_user_id' => 'acct_legacy', 'access_token' => 'sk_legacy', 'livemode' => false],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_legacy',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNull($resolver->resolve(self::STORE_ID, 'USD'));
        $gbp = $resolver->resolve(self::STORE_ID, 'GBP');
        $this->assertSame(['acct_legacy', false, 'GBP'], [$gbp['stripeAccountId'], $gbp['legacy'], $gbp['currency']]);
    }

    /**
     * PUT and GET stripe/configuration: every call checks the currency's
     * connection with Stripe in full before its response is built, changed
     * or not and however often (never throttled away), once per request,
     * each connection in its own environment. Nothing is left for after the
     * response.
     */
    public function test_stripe_settings_check_the_currency_connection_before_the_response(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['base_url' => 'https://shop.example.test']);
        $fresh = fn (string $currency) => $this->chargeable($currency) + ['linkPayments' => 'active', 'verifiedAt' => now()->toIso8601String()];
        $this->connect('GBP', 'acct_gb', status: $fresh('GBP'));
        $this->connect('EUR', 'acct_eu_live', true, $fresh('EUR'));
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\RefreshStripeWalletEligibility::class]);
        $accountReads = function (string $accountId, string $secret) {
            $reads = 0;
            foreach ($this->stripeApi->requests as $i => $request) {
                if ($request['path'] === '/v1/accounts/' . $accountId) {
                    $this->assertSame('Bearer ' . $secret, $this->stripeApi->authorizationFor($i));
                    $reads++;
                }
            }

            return $reads;
        };
        $call = function (array $body, string $method = 'update') use ($accountReads) {
            $this->stripeApi->requests = [];
            $this->saveSettings($body, $method)->assertOk();

            return [$accountReads('acct_gb', 'sk_test_connect_platform'), $accountReads('acct_eu_live', 'sk_live_connect_platform')];
        };

        // Nothing that decides eligibility changed, and it is fresh: still a
        // full check (the merchant may have changed something in Stripe),
        // once, for the sandbox connection only.
        $this->assertSame([1, 0], $call(['currency' => 'GBP', 'configuration' => ['statementDescriptor' => 'ACME STORE']]));
        // Google Pay switched on, and saved again seconds later: each save checks.
        $this->assertSame([1, 0], $call(['currency' => 'GBP', 'configuration' => ['paymentMethods' => ['googlePay' => true]]]));
        $this->assertSame([1, 0], $call(['currency' => 'GBP', 'configuration' => ['statementDescriptor' => 'ACME SHOP']]));
        // Opening the settings (GET) checks too, every time.
        $this->assertSame([1, 0], $call(['currency' => 'GBP'], 'show'));
        $this->assertSame([1, 0], $call(['currency' => 'GBP'], 'show'));
        // The live currency checks the live connection with the live key only.
        $this->assertSame([0, 1], $call(['currency' => 'EUR', 'configuration' => ['paymentMethods' => ['googlePay' => true]]]));
        $this->assertSame([0, 1], $call(['currency' => 'EUR'], 'show'));

        // Never a second full check after the response. (Parts this fake
        // Stripe could not serve are retried later as stale-only checks,
        // throttled, as any failed part is.)
        $this->assertCount(0, \Illuminate\Support\Facades\Bus::dispatchedAfterResponse(
            \App\Jobs\RefreshStripeWalletEligibility::class,
            fn ($job) => $job->onlyIfStale === false
        ));
    }

    /**
     * GET returns the result of the check it just ran; PUT saves first, then
     * checks the saved currency's account, then answers with the effective
     * settings of both.
     */
    public function test_stripe_settings_answer_with_the_refreshed_eligibility(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['base_url' => 'https://shop.example.test']);
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP') + ['verifiedAt' => now()->toIso8601String()]);
        $domain = fn (string $applePay, string $googlePay) => ['object' => 'list', 'has_more' => false, 'url' => '/v1/payment_method_domains', 'data' => [[
            'id' => 'pmd_shop', 'object' => 'payment_method_domain', 'domain_name' => 'shop.example.test', 'enabled' => true,
            'apple_pay' => ['status' => $applePay], 'google_pay' => ['status' => $googlePay], 'link' => ['status' => 'active'],
            'livemode' => false, 'created' => 1,
        ]]];
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', true))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp']])
            ->on('GET', '/v1/payment_method_domains', $domain('inactive', 'active'));

        // PUT: saved, checked, answered with the fresh result (never verified before).
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethods' => ['googlePay' => true, 'applePay' => true]]])
            ->assertOk()
            ->assertJsonPath('data.resolvedSettings.settings.paymentMethods.googlePay', true)
            ->assertJsonPath('data.resolvedSettings.effective.googlePay', true)
            ->assertJsonPath('data.resolvedSettings.effective.applePay', false)
            ->assertJsonPath('data.resolvedSettings.effective.applePayUnavailableReason', 'payment_method_domain_inactive')
            ->assertJsonPath('data.storefrontAvailability.paymentOptions.googlePay', true);

        // Stripe now reports Apple Pay active: the next GET shows it at once.
        $this->stripeApi->on('GET', '/v1/payment_method_domains', $domain('active', 'active'));
        $this->saveSettings(['currency' => 'GBP'], 'show')
            ->assertOk()
            ->assertJsonPath('data.resolvedSettings.effective.applePay', true)
            ->assertJsonPath('data.resolvedSettings.effective.applePayUnavailableReason', null)
            ->assertJsonPath('data.storefrontAvailability.paymentOptions.applePay', true);
        // The merchant's preferences are what was saved.
        $saved = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->configuration['payment_methods'];
        $this->assertSame([true, true], [$saved['apple_pay'], $saved['google_pay']]);
    }

    /**
     * Stripe cannot be read: GET and PUT still answer (from the last verified
     * result), the saved settings are intact, and the failure is recorded so
     * the next read retries it.
     */
    public function test_stripe_settings_survive_a_failed_check(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['base_url' => 'https://shop.example.test']);
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP') + ['verifiedAt' => now()->toIso8601String()]);
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', ['error' => ['message' => 'Stripe is unavailable', 'type' => 'api_error']], 500)
            ->on('GET', '/v1/payment_method_domains', ['error' => ['message' => 'Stripe is unavailable', 'type' => 'api_error']], 500);
        $row = fn () => StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first();

        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethods' => ['googlePay' => true], 'statementDescriptor' => 'ACME STORE']])
            ->assertOk()
            ->assertJsonPath('data.resolvedSettings.settings.paymentMethods.googlePay', true)
            ->assertJsonPath('data.resolvedSettings.settings.statementDescriptor', 'ACME STORE')
            ->assertJsonPath('data.resolvedSettings.effective.card', true)
            ->assertJsonPath('data.resolvedSettings.effective.googlePay', false);
        $saved = $row()->configuration;
        $this->assertTrue($saved['payment_methods']['google_pay']);
        $this->assertSame('ACME STORE', $saved['statement_descriptor']);
        // The last verified account result is kept; the failed part is retried later.
        $this->assertTrue($row()->account_status['chargesEnabled']);
        $this->assertArrayHasKey('account', $row()->account_status['refreshFailures'] ?? []);

        $this->saveSettings(['currency' => 'GBP'], 'show')->assertOk()
            ->assertJsonPath('data.resolvedSettings.settings.statementDescriptor', 'ACME STORE');
        $this->assertSame($saved, $row()->configuration);
    }

    /**
     * A full check asked for while another check of the same connection is
     * running is not dropped: it runs once the running check ends, so a
     * change made in Stripe meanwhile is read. A stale-only check that finds
     * one running is skipped.
     */
    public function test_a_check_requested_while_one_runs_is_run_after_it(): void
    {
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        $refresher = app(\App\Services\StripeWalletEligibilityRefresher::class);
        $reads = 0;
        $this->mock(\App\Services\StripeAccountStatusService::class, function ($mock) use (&$reads, $refresher) {
            $mock->shouldReceive('fetch')->andReturnUsing(function () use (&$reads, $refresher) {
                $reads++;
                if ($reads === 1) {
                    // Concurrent triggers while this check runs: a stale-only
                    // one is skipped, a full one is queued; neither reads Stripe.
                    $this->assertNull($refresher->refresh(self::STORE_ID, 'GBP', 'acct_gb', 'sandbox', true));
                    $this->assertNull($refresher->refresh(self::STORE_ID, 'GBP', 'acct_gb', 'sandbox', false));
                }

                return ['chargesEnabled' => $reads > 1, 'cardPayments' => $reads > 1 ? 'active' : 'inactive',
                    'country' => 'GB', 'supportedCurrencies' => ['GBP'], 'verifiedAt' => now()->toIso8601String()];
            });
        });

        $status = $refresher->refresh(self::STORE_ID, 'GBP', 'acct_gb', 'sandbox', false);

        // The queued check ran after the first one and recorded the latest state.
        $this->assertSame(2, $reads);
        $this->assertTrue($status['chargesEnabled']);
        $this->assertTrue(StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status['chargesEnabled']);
    }

    /**
     * Stripe failing during a check keeps the last verified result, logs it
     * and marks the part stale so the next read retries it; a later
     * successful check clears that.
     */
    public function test_a_failed_check_keeps_the_last_verified_result_and_is_retried(): void
    {
        $verified = $this->chargeable('GBP') + ['verifiedAt' => now()->toIso8601String()];
        $this->connect('GBP', 'acct_gb', status: $verified);
        $refresher = app(\App\Services\StripeWalletEligibilityRefresher::class);
        $record = fn () => StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status;
        $wanted = ['card' => true, 'applePay' => false, 'googlePay' => false, 'link' => false];
        $this->assertSame([], \App\Services\StripeWalletEligibilityRefresher::staleParts($record(), null, null, $wanted));

        // Stripe unavailable (no route registered: every read fails).
        $refresher->refresh(self::STORE_ID, 'GBP', 'acct_gb', 'sandbox', false);
        $status = $record();
        $this->assertTrue($status['chargesEnabled'], 'The last verified result is kept.');
        $this->assertSame($verified['verifiedAt'], $status['verifiedAt']);
        $this->assertArrayHasKey('account', $status['refreshFailures']);
        $this->assertSame(['account'], \App\Services\StripeWalletEligibilityRefresher::staleParts($status, null, null, $wanted));

        // Stripe answers again: the latest capabilities are recorded and the failure cleared.
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', false))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp']]);
        $refresher->refresh(self::STORE_ID, 'GBP', 'acct_gb', 'sandbox', true);
        $status = $record();
        $this->assertFalse($status['chargesEnabled']);
        $this->assertArrayNotHasKey('refreshFailures', $status);
    }

    /**
     * The check scheduled by a settings save runs after the response, with
     * the settings just saved, on the connection's own account and with the
     * key of its own environment (read-only).
     */
    public function test_the_check_after_a_settings_save_uses_the_saved_settings_and_its_own_environment(): void
    {
        DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->update(['base_url' => 'https://shop.example.test']);
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP') + ['verifiedAt' => now()->toIso8601String()]);
        $this->stripeApi
            ->on('GET', '/v1/accounts/acct_gb', $this->accountPayload('acct_gb', 'GB', true))
            ->on('GET', '/v1/country_specs/GB', ['id' => 'GB', 'object' => 'country_spec', 'supported_payment_currencies' => ['gbp']])
            ->on('GET', '/v1/payment_method_domains', ['object' => 'list', 'has_more' => false, 'url' => '/v1/payment_method_domains', 'data' => [[
                'id' => 'pmd_shop', 'object' => 'payment_method_domain', 'domain_name' => 'shop.example.test', 'enabled' => true,
                'apple_pay' => ['status' => 'inactive'], 'google_pay' => ['status' => 'active'], 'link' => ['status' => 'active'],
                'livemode' => false, 'created' => 1,
            ]]]);

        // Checked once the save is committed, before the response, which
        // already shows the result.
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethods' => ['googlePay' => true]]])->assertOk()
            ->assertJsonPath('data.resolvedSettings.effective.googlePay', true);

        $requests = $this->stripeApi->requests;
        $this->assertContains('/v1/payment_method_domains', array_column($requests, 'path'));
        $this->assertSame(['GET'], array_values(array_unique(array_column($requests, 'method'))));
        foreach (array_keys($requests) as $i) {
            $this->assertSame('Bearer sk_test_connect_platform', $this->stripeApi->authorizationFor($i));
            // The account itself is read as the platform; everything else on it.
            if (!in_array($requests[$i]['path'], ['/v1/country_specs/GB', '/v1/accounts/acct_gb'], true)) {
                $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($i));
            }
        }
        $wallets = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->account_status['wallets'];
        $this->assertSame(['acct_gb', 'shop.example.test', 'active'], [$wallets['accountId'], $wallets['domain'], $wallets['googlePay']['status']]);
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
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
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

    public function test_abandoned_webhook_claim_is_recovered_with_fencing_against_old_owner(): void
    {
        $event = (object) ['id' => 'evt_recovered', 'type' => 'payment_intent.succeeded', 'livemode' => false];
        $oldOwner = app(StripeWebhookEventLedger::class);
        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $oldOwner->claim(self::STORE_ID, $event, 'platform'));
        $this->assertSame(StripeWebhookEventLedger::IN_PROGRESS, app(StripeWebhookEventLedger::class)->claim(self::STORE_ID, $event, 'platform'));

        DB::connection('tenant')->table('stripe_webhook_events')
            ->where('store_id', self::STORE_ID)->where('event_id', 'evt_recovered')
            ->update(['updated_at' => now()->subMinutes(StripeWebhookEventLedger::STALE_CLAIM_MINUTES + 1)]);

        $recoveryOwner = app(StripeWebhookEventLedger::class);
        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $recoveryOwner->claim(self::STORE_ID, $event, 'platform'));
        $this->assertFalse($oldOwner->ownsClaim(self::STORE_ID, 'evt_recovered'));
        $this->assertFalse($oldOwner->markProcessed(self::STORE_ID, 'evt_recovered'));
        $this->assertFalse($oldOwner->release(self::STORE_ID, 'evt_recovered'));
        $this->assertTrue($recoveryOwner->markProcessed(self::STORE_ID, 'evt_recovered'));
        $this->assertSame(StripeWebhookEventLedger::DUPLICATE, app(StripeWebhookEventLedger::class)->claim(self::STORE_ID, $event, 'platform'));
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
    // Store identifier mapping (central stores.id vs legacy_store_id)
    // ------------------------------------------------------------------

    public function test_each_store_resolves_its_own_account_by_tenant_store_id_and_central_mapping(): void
    {
        $this->connect('GBP', 'acct_gb');
        StoreStripeCurrencyConnection::create([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true, 'configuration' => [],
            'credentials' => ['stripe_user_id' => 'acct_other_store', 'access_token' => 'sk_other', 'livemode' => false],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $resolver = app(\App\Services\StripeCurrencyConnectionResolver::class);

        $mine = $resolver->resolve(self::STORE_ID, 'GBP');
        $other = $resolver->resolve(self::OTHER_STORE_ID, 'GBP');

        // Tenant rows use legacy_store_id; central rows use stores.id.
        $this->assertSame(['acct_gb', self::STORE_ID], [$mine['stripeAccountId'], $mine['storeId']]);
        $this->assertSame(['acct_other_store', self::OTHER_STORE_ID], [$other['stripeAccountId'], $other['storeId']]);
        // Central IDs are never tenant store IDs: no account for "store 1" or "store 2".
        $this->assertNull($resolver->resolve(1, 'GBP'));
        $this->assertNull($resolver->resolve(2, 'GBP'));
    }

    public function test_store_id_is_legacy_store_id_only_so_overlapping_primary_keys_never_select_another_store(): void
    {
        $this->overlappingStores();
        $identity = app(\App\Services\StoreIdentity::class);
        $resolver = app(\App\Services\StripeCurrencyConnectionResolver::class);
        $this->connect('GBP', 'acct_gb');

        // Store IDs resolve by legacy_store_id only.
        $this->assertSame(self::STORE_HASH, $identity->storeForStoreId(self::STORE_ID)->store_hash);
        $this->assertSame(self::OTHER_STORE_HASH, $identity->storeForStoreId(self::OTHER_STORE_ID)->store_hash);
        $this->assertSame(self::OVERLAP_HASH, $identity->storeForStoreId(30)->store_hash);
        // Primary keys are never store IDs: 1 and 2 are not stores, and the
        // stores whose primary keys are 10 and 20 are not stores 10 and 20.
        $this->assertNull($identity->storeForStoreId(1));
        $this->assertNull($identity->storeForStoreId(2));
        $this->assertNull($identity->storeId(DB::connection('central')->table('stores')->where('store_hash', self::NO_LEGACY_HASH)->first()));
        $this->assertSame(30, $identity->storeId(DB::connection('central')->table('stores')->where('store_hash', self::OVERLAP_HASH)->first()));

        // Stripe accounts: only the store that owns the account resolves it.
        $this->assertSame('acct_gb', $resolver->resolveForRequest($this->storeRequest(), 'GBP')['stripeAccountId']);
        $this->assertNull($resolver->resolveForRequest($this->requestFor(self::OVERLAP_HASH), 'GBP'));
        $this->assertNull($resolver->resolve(1, 'GBP'));
        $this->assertThrows(
            fn () => $resolver->resolveForRequest($this->requestFor(self::NO_LEGACY_HASH), 'GBP'),
            \RuntimeException::class,
            'legacy_store_id'
        );

        // A connected tenant database must belong to the store ID's store.
        $original = config('database.connections.tenant.database');
        try {
            config(['database.connections.tenant.database' => 'tenant_store_one']);
            $this->assertSame(self::STORE_HASH, $identity->storeForStoreId(self::STORE_ID)->store_hash);
            $this->assertNull($identity->storeForStoreId(self::OTHER_STORE_ID));
            $this->assertNull($identity->storeForStoreId(30));
        } finally {
            config(['database.connections.tenant.database' => $original]);
        }
    }

    public function test_dashboard_connect_uses_the_x_store_hash_stores_legacy_id_and_refuses_a_store_without_one(): void
    {
        $this->overlappingStores();
        DB::connection('tenant')->table('currencies')->insert([
            'store_id' => 30, 'code' => 'USD', 'name' => 'USD', 'enabled' => true, 'is_default' => true, 'is_transactional' => true,
        ]);

        $request = $this->requestFor(self::OVERLAP_HASH, ['environment' => 'sandbox', 'currency' => 'USD']);
        $response = app(StripeConnectController::class)->connect($request);
        parse_str((string) parse_url($response->getData(true)['authorization_url'], PHP_URL_QUERY), $query);
        $state = Cache::get('stripe_connect_state:' . hash('sha256', $query['state']));
        $this->assertSame(self::OVERLAP_HASH, $state['store_hash']);

        // Its primary key (10) equals store 1's store ID, but it has no store ID.
        $refused = app(StripeConnectController::class)->connect(
            $this->requestFor(self::NO_LEGACY_HASH, ['environment' => 'sandbox', 'currency' => 'USD'])
        );
        $this->assertSame(400, $refused->getStatusCode());
    }

    public function test_connect_webhook_routes_an_account_by_store_id_not_by_an_overlapping_primary_key(): void
    {
        $this->overlappingStores();
        StoreStripeCurrencyConnection::create([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true, 'configuration' => [],
            'credentials' => ['stripe_user_id' => 'acct_other_store', 'access_token' => 'sk_other', 'livemode' => false],
        ]);
        // Registered to store ID 20 (store 2). The store whose primary key is 20 must not receive it.
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_other_store',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->connectWebhook($this->event('evt_route', 'account.updated',
            $this->accountPayload('acct_other_store', 'GB', true), 'acct_other_store'))->assertOk();

        $this->assertTrue(StoreStripeCurrencyConnection::forStore(self::OTHER_STORE_ID)->forCurrency('GBP')->first()->account_status['chargesEnabled']);
        $this->assertSame(1, DB::connection('tenant')->table('stripe_webhook_events')->where('store_id', self::OTHER_STORE_ID)->count());
        $this->assertSame(0, DB::connection('tenant')->table('stripe_webhook_events')->where('store_id', 30)->count());
    }

    public function test_rekey_migration_moves_central_accounts_to_store_ids_safely_and_reversibly(): void
    {
        $this->overlappingStores();
        $central = DB::connection('central')->table('stripe_currency_accounts');
        // Pre-migration data: keyed by stores.id (1, 2 and the overlapping store's 20).
        $central->clone()->insert([
            ['store_id' => 1, 'currency' => 'USD', 'stripe_account_id' => 'acct_one', 'livemode' => false, 'is_active' => true],
            ['store_id' => 2, 'currency' => 'USD', 'stripe_account_id' => 'acct_two', 'livemode' => false, 'is_active' => true],
            ['store_id' => 20, 'currency' => 'USD', 'stripe_account_id' => 'acct_overlap', 'livemode' => false, 'is_active' => true],
        ]);
        $keys = fn () => $central->clone()->orderBy('stripe_account_id')->pluck('store_id', 'stripe_account_id')->map(fn ($id) => (int) $id)->all();
        $migration = require database_path('migrations/central/2026_12_02_000001_rekey_stripe_currency_accounts_to_legacy_store_id.php');

        $migration->up();
        $expected = ['acct_one' => self::STORE_ID, 'acct_overlap' => 30, 'acct_two' => self::OTHER_STORE_ID];
        $this->assertSame($expected, $keys());

        // Repeating it (e.g. after an interruption) maps from the saved keys.
        $migration->up();
        $this->assertSame($expected, $keys());

        $migration->down();
        $this->assertSame(['acct_one' => 1, 'acct_overlap' => 20, 'acct_two' => 2], $keys());
        $this->assertFalse(Schema::connection('central')->hasTable('stripe_currency_accounts_store_key_backup'));

        // A record for a store without a legacy_store_id stops the migration unchanged.
        $central->clone()->insert(['store_id' => self::STORE_ID, 'currency' => 'EUR', 'stripe_account_id' => 'acct_no_legacy', 'livemode' => false, 'is_active' => true]);
        $this->assertThrows(fn () => $migration->up(), \RuntimeException::class, 'legacy_store_id');
        $this->assertSame(['acct_no_legacy' => self::STORE_ID, 'acct_one' => 1, 'acct_overlap' => 20, 'acct_two' => 2], $keys());
    }

    public function test_repair_command_reports_then_rekeys_only_rows_saved_with_the_central_store_id(): void
    {
        $this->stripeMethod();
        // Saved with central stores.id 1 instead of tenant store ID 10.
        StoreStripeCurrencyConnection::create([
            'store_id' => 1, 'currency' => 'EUR', 'stripe_account_id' => 'acct_eu',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true, 'configuration' => ['payment_methods' => ['card' => true]],
            'credentials' => ['stripe_user_id' => 'acct_eu', 'access_token' => 'sk_eu', 'livemode' => false],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::STORE_ID, 'currency' => 'EUR', 'stripe_account_id' => 'acct_eu',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $tenant = DB::connection('tenant');
        $tenant->table('store_payment_methods')->insert([
            ['store_id' => 1, 'method_code' => 'cash_on_delivery', 'category' => 'offline', 'display_name' => 'COD'],
            // Conflicts with the existing stripe row for store 10: manual review.
            ['store_id' => 1, 'method_code' => 'stripe', 'category' => 'online', 'display_name' => 'Stripe (stale)'],
            // Not this store's central ID either: report only.
            ['store_id' => 99, 'method_code' => 'check', 'category' => 'offline', 'display_name' => 'Check'],
        ]);
        $resolver = app(\App\Services\StripeCurrencyConnectionResolver::class);

        // The misattributed row is invisible to the store (and inconsistent with central).
        $this->assertThrows(fn () => $resolver->resolve(self::STORE_ID, 'EUR'), \RuntimeException::class);

        $this->artisan('stripe:repair-store-ids', ['--store-hash' => self::STORE_HASH])
            ->expectsOutputToContain('"table":"store_stripe_currency_connections","foundStoreId":1,"rows":1,"classification":"central_store_id_used","wouldRekey":1')
            ->expectsOutputToContain('"table":"store_payment_methods","foundStoreId":1,"rows":2,"classification":"central_store_id_used","wouldRekey":1,"manualReview":1')
            ->expectsOutputToContain('"foundStoreId":99,"rows":1,"classification":"unknown_store_id"')
            ->expectsOutputToContain('"classification":"active_central_mapping_without_tenant_connection"')
            ->doesntExpectOutputToContain('acct_')
            ->assertSuccessful();
        $this->assertSame(1, (int) $tenant->table('store_stripe_currency_connections')->where('currency', 'EUR')->value('store_id'));

        $this->artisan('stripe:repair-store-ids', ['--store-hash' => self::STORE_HASH, '--apply' => true])->assertSuccessful();

        $this->assertSame(self::STORE_ID, (int) $tenant->table('store_stripe_currency_connections')->where('currency', 'EUR')->value('store_id'));
        $this->assertSame(self::STORE_ID, (int) $tenant->table('store_payment_methods')->where('method_code', 'cash_on_delivery')->value('store_id'));
        $this->assertSame(1, $tenant->table('store_payment_methods')->where('store_id', 1)->where('method_code', 'stripe')->count());
        $this->assertSame(1, $tenant->table('store_payment_methods')->where('store_id', self::STORE_ID)->where('method_code', 'stripe')->count());
        $this->assertSame(99, (int) $tenant->table('store_payment_methods')->where('method_code', 'check')->value('store_id'));
        $this->assertSame('acct_eu', $resolver->resolve(self::STORE_ID, 'EUR')['stripeAccountId']);
        // Encrypted credentials survive the re-key.
        $this->assertSame('sk_eu', StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('EUR')->first()->credentials['access_token']);
    }

    // ------------------------------------------------------------------
    // One connection record per store currency
    // ------------------------------------------------------------------

    public function test_connecting_and_reconnecting_keeps_one_record_per_currency_in_both_tables(): void
    {
        $this->stripeMethod();
        $service = app(\App\Services\StripeCurrencyConnectionService::class);

        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd_a'));
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd_a'));
        $this->assertSame([1, 1], $this->recordCounts('USD'));
        $tenantId = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->value('id');
        $centralId = DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'USD')->value('id');

        $service->connect(self::STORE_ID, 'GBP', $this->oauth('acct_gbp'));
        $this->assertSame([1, 1], $this->recordCounts('GBP'));

        // Reconnect with another account, then switch that account to live.
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd_b'));
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd_b', livemode: true));

        $this->assertSame([1, 1], $this->recordCounts('USD'));
        $usd = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $central = DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'USD')->first();
        $this->assertSame([$tenantId, $centralId], [$usd->id, $central->id]);
        $this->assertSame(['acct_usd_b', true], [$usd->stripe_account_id, $usd->livemode]);
        $this->assertSame(['acct_usd_b', true, true], [$central->stripe_account_id, (bool) $central->livemode, (bool) $central->is_active]);
        $this->assertSame('acct_gbp', StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->value('stripe_account_id'));
    }

    public function test_disabling_usd_deletes_its_records_only_and_reconnect_creates_one_clean_record(): void
    {
        $this->stripeMethod();
        $service = app(\App\Services\StripeCurrencyConnectionService::class);
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd'));
        $service->connect(self::STORE_ID, 'GBP', $this->oauth('acct_gbp'));
        $service->connect(self::OTHER_STORE_ID, 'USD', $this->oauth('acct_other_usd'));
        StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')
            ->update(['is_enabled' => true, 'configuration' => json_encode(['statement_descriptor' => 'OLD USD'])]);
        $payment = $this->payment('pi_usd_hist', 'acct_usd', 'USD', status: 'completed');
        $ledger = app(StripeWebhookEventLedger::class);
        $ledger->claim(self::STORE_ID, (object) ['id' => 'evt_hist', 'type' => 'charge.refunded', 'livemode' => false], 'connect');
        $ledger->markProcessed(self::STORE_ID, 'evt_hist');
        Http::fake(['connect.stripe.com/oauth/deauthorize' => Http::response(['stripe_user_id' => 'acct_usd'])]);

        app(\App\Services\PaymentSettingsService::class)->disableCurrency(self::STORE_ID, 'stripe', 'USD');

        Http::assertSent(fn ($request) => ($request['stripe_user_id'] ?? null) === 'acct_usd');
        $this->assertSame([0, 0], $this->recordCounts('USD'));
        $this->assertSame(
            ['isEnabled' => false, 'isConfigured' => false],
            \App\Models\StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first()
                ->configuration['currencySettings']['USD']
        );
        // GBP and the other store are untouched.
        $this->assertSame([1, 1], $this->recordCounts('GBP'));
        $this->assertSame('acct_other_usd', StoreStripeCurrencyConnection::forStore(self::OTHER_STORE_ID)->forCurrency('USD')->value('stripe_account_id'));
        $this->assertTrue(DB::connection('central')->table('stripe_currency_accounts')->where('store_id', self::OTHER_STORE_ID)->where('currency', 'USD')->exists());
        // Checkout and storefront stop offering USD Stripe.
        $this->assertNull(app(\App\Services\StripeCurrencyConnectionResolver::class)->resolve(self::STORE_ID, 'USD'));
        try {
            app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'USD');
            $this->fail('A removed USD connection must not produce checkout options.');
        } catch (StripeAccountUnavailableException) {
        }
        // History is intact and the old payment still resolves its own account.
        $this->assertSame('acct_usd', $payment->fresh()->stripe_account_id);
        $this->assertSame(
            ['acct_usd', 'sandbox'],
            array_values(array_intersect_key(
                app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForPayment($payment->fresh()),
                array_flip(['stripeAccountId', 'environment'])
            ))
        );
        $this->assertSame(1, DB::connection('tenant')->table('stripe_webhook_events')->where('event_id', 'evt_hist')->count());

        // Reconnect (a user action): exactly one record, active again with
        // fresh settings. This sandbox account has no verified status, so it
        // stays connected but unavailable until Stripe reports it can charge
        // (there is no platform fallback).
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd'));
        $this->assertSame([1, 1], $this->recordCounts('USD'));
        $usd = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $this->assertTrue($usd->is_connected);
        $this->assertFalse($usd->is_enabled);
        $this->assertFalse($this->storefrontAvailability('USD')['available']);
    }

    public function test_an_account_cannot_be_shared_between_stores_or_currencies(): void
    {
        $this->stripeMethod();
        $service = app(\App\Services\StripeCurrencyConnectionService::class);
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_shared'));

        foreach ([[self::OTHER_STORE_ID, 'USD'], [self::STORE_ID, 'GBP']] as [$storeId, $currency]) {
            try {
                $service->connect($storeId, $currency, $this->oauth('acct_shared'));
                $this->fail("acct_shared must not be connected to {$storeId}/{$currency}.");
            } catch (\RuntimeException) {
            }
        }

        $this->assertSame(1, DB::connection('central')->table('stripe_currency_accounts')->count());
        $this->assertSame(1, StoreStripeCurrencyConnection::count());
        $this->assertSame(self::STORE_ID, (int) StoreStripeCurrencyConnection::query()->value('store_id'));
    }

    public function test_repair_keeps_the_connected_accounts_record_not_the_newest_and_unblocks_the_unique_migration(): void
    {
        $this->storeCurrencyUniqueMigration()->down();
        $central = DB::connection('central')->table('stripe_currency_accounts');
        // USD: the tenant is connected to acct_usd_live, which is the OLDEST
        // central row; a newer active row points at a superseded account.
        $this->connect('USD', 'acct_usd_live');
        $central->clone()->where('stripe_account_id', 'acct_usd_live')->update(['is_active' => false]);
        $central->clone()->insert([
            ['store_id' => self::STORE_ID, 'currency' => 'USD', 'stripe_account_id' => 'acct_usd_old', 'livemode' => false, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => self::STORE_ID, 'currency' => 'USD', 'stripe_account_id' => 'acct_usd_newest', 'livemode' => false, 'is_active' => true, 'created_at' => now()->addDay(), 'updated_at' => now()->addDay()],
            // GBP: closed tenant row plus its old central row.
            ['store_id' => self::STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_gbp_closed', 'livemode' => false, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()],
            // EUR: active central row but no tenant row for this store ID.
            ['store_id' => self::STORE_ID, 'currency' => 'EUR', 'stripe_account_id' => 'acct_eur_orphan', 'livemode' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => 'GBP', 'is_connected' => false,
            'stripe_account_id' => null, 'credentials' => null,
        ]);
        $payment = $this->payment('pi_old', 'acct_usd_old', 'USD', status: 'completed');

        $this->assertThrows(fn () => $this->storeCurrencyUniqueMigration()->up(), \RuntimeException::class, 'stripe:repair-currency-connections');

        $this->artisan('stripe:repair-currency-connections', ['--store-hash' => self::STORE_HASH])
            ->expectsOutputToContain('"currency":"USD","action":"keep_connected_account"')
            ->expectsOutputToContain('"currency":"GBP","action":"remove_disconnected"')
            ->expectsOutputToContain('"currency":"EUR","action":"manual_review"')
            ->doesntExpectOutputToContain('acct_')
            ->assertSuccessful();
        $this->assertSame(5, $central->clone()->count());

        $this->artisan('stripe:repair-currency-connections', ['--store-hash' => self::STORE_HASH, '--apply' => true])->assertSuccessful();

        $usd = $central->clone()->where('currency', 'USD')->get();
        $this->assertSame([['acct_usd_live', true]], $usd->map(fn ($row) => [$row->stripe_account_id, (bool) $row->is_active])->all());
        $this->assertSame([0, 0], $this->recordCounts('GBP'));
        $this->assertSame('acct_eur_orphan', $central->clone()->where('currency', 'EUR')->value('stripe_account_id'));
        $this->assertSame('acct_usd_live', app(\App\Services\StripeCurrencyConnectionResolver::class)->resolve(self::STORE_ID, 'USD')['stripeAccountId']);
        // The superseded account's payment still resolves from its snapshot.
        $this->assertSame('acct_usd_old', app(\App\Services\StripeCurrencyConnectionResolver::class)->resolveForPayment($payment)['stripeAccountId']);

        $this->storeCurrencyUniqueMigration()->up();
        $this->expectException(\Illuminate\Database\QueryException::class);
        $central->clone()->insert(['store_id' => self::STORE_ID, 'currency' => 'USD', 'stripe_account_id' => 'acct_usd_dup', 'livemode' => false, 'is_active' => true]);
    }

    // ------------------------------------------------------------------
    // Connection-to-configuration lifecycle
    // ------------------------------------------------------------------

    public function test_first_connection_of_a_chargeable_account_activates_only_that_currency(): void
    {
        $this->stripeMethod();
        $this->perCurrencySettings(['EUR' => ['isEnabled' => false, 'isConfigured' => false, 'statement_descriptor' => 'EUR SHOP']]);

        app(\App\Services\StripeCurrencyConnectionService::class)
            ->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd', livemode: true), $this->chargeable('USD'));

        $usd = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $this->assertTrue($usd->is_enabled);
        $this->assertTrue($usd->is_configured);
        $this->assertSame(['card' => true], $usd->configuration['payment_methods']);
        $settings = $this->stripeSettings();
        $this->assertTrue($settings['currencySettings']['USD']['isEnabled']);
        $this->assertTrue($settings['currencySettings']['USD']['isConfigured']);
        // EUR is untouched.
        $this->assertSame(['isEnabled' => false, 'isConfigured' => false, 'statement_descriptor' => 'EUR SHOP'], $settings['currencySettings']['EUR']);
        $method = \App\Models\StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first();
        $this->assertSame(['isEnabled' => true, 'isConfigured' => true], array_intersect_key(
            app(\App\Services\PaymentSettingsService::class)->getEffectiveSettings($method, 'USD'), array_flip(['isEnabled', 'isConfigured'])
        ));
    }

    public function test_reconnecting_keeps_saved_settings_and_updates_the_existing_records(): void
    {
        $this->stripeMethod();
        $this->perCurrencySettings(['USD' => [
            'isEnabled' => false, 'isConfigured' => false, 'transaction_type' => 'authorize_capture',
            'statement_descriptor' => 'MY SHOP', 'payment_methods' => ['card' => true, 'link' => true],
        ]]);
        $service = app(\App\Services\StripeCurrencyConnectionService::class);

        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_old', livemode: true), $this->chargeable('USD'));
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_new', livemode: true), $this->chargeable('USD'));

        $this->assertSame(1, StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->count());
        $this->assertSame(1, DB::connection('central')->table('stripe_currency_accounts')->where('currency', 'USD')->count());
        $usd = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $this->assertSame('acct_new', $usd->stripe_account_id);
        $this->assertTrue($usd->is_enabled);
        $entry = $this->stripeSettings()['currencySettings']['USD'];
        $this->assertSame(['authorize_capture', 'MY SHOP', ['card' => true, 'link' => true], true, true], [
            $entry['transaction_type'], $entry['statement_descriptor'], $entry['payment_methods'], $entry['isEnabled'], $entry['isConfigured'],
        ]);
    }

    public function test_live_account_that_cannot_charge_waits_and_activates_when_stripe_enables_it(): void
    {
        $this->stripeMethod();
        $service = app(\App\Services\StripeCurrencyConnectionService::class);

        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd', livemode: true), ['chargesEnabled' => false, 'cardPayments' => 'inactive']);
        $usd = StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $this->assertFalse($usd->is_enabled);
        $this->assertFalse($usd->is_configured);
        // Credentials are stored, but they are not proof of a configured method.
        $this->assertSame('sk_acct_usd', $usd->credentials['access_token']);

        $service->recordAccountStatus(self::STORE_ID, 'acct_usd', $this->chargeable('USD'));
        $usd->refresh();
        $this->assertTrue($usd->is_enabled);
        $this->assertTrue($usd->is_configured);
    }

    public function test_a_user_disable_survives_background_refreshes_and_only_a_user_action_lifts_it(): void
    {
        $this->stripeMethod();
        $this->perCurrencySettings([]);
        // Stripe is unreachable for the revocation: USD is disabled but keeps its connection.
        Http::fake(['connect.stripe.com/oauth/deauthorize' => Http::response(['error' => 'unavailable'], 503)]);
        $service = app(\App\Services\StripeCurrencyConnectionService::class);
        $settings = app(\App\Services\PaymentSettingsService::class);
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd', livemode: true), $this->chargeable('USD'));
        $service->connect(self::STORE_ID, 'GBP', $this->oauth('acct_gb', livemode: true), $this->chargeable('GBP'));

        try {
            $settings->disableCurrency(self::STORE_ID, 'stripe', 'USD');
            $this->fail('The revocation failure must be reported.');
        } catch (\RuntimeException) {
        }
        $usd = fn () => StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('USD')->first();
        $this->assertTrue($usd()->is_connected);
        $this->assertFalse($usd()->is_enabled);

        // Background refreshes (webhook / refresh command) never re-enable it.
        $service->recordAccountStatus(self::STORE_ID, 'acct_usd', $this->chargeable('USD'));
        $this->assertSame('unchanged', $service->syncActivation(self::STORE_ID, 'USD', $this->chargeable('USD'), false));
        $this->assertFalse($usd()->is_enabled);
        $this->assertTrue(StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->is_enabled);

        // Completing OAuth again is a user action: it re-enables USD.
        $service->connect(self::STORE_ID, 'USD', $this->oauth('acct_usd', livemode: true), $this->chargeable('USD'));
        $this->assertTrue($usd()->is_enabled);
        $this->assertArrayNotHasKey('USD', $this->stripeSettings()['stripeLifecycle'] ?? []);
    }

    // ------------------------------------------------------------------
    // Sandbox: completed onboarding vs blank test account
    // ------------------------------------------------------------------

    public function test_sandbox_with_completed_onboarding_charges_the_connected_test_account(): void
    {
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));

        $this->assertSame(['stripe_account' => 'acct_gb'], app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'GBP'));
        $this->assertSame('sk_test_connect_platform', Stripe::getApiKey());
        $availability = $this->storefrontAvailability('GBP');
        $this->assertTrue($availability['available']);
        $this->assertSame([
            'stripeAccountId' => 'acct_gb', 'publishableKey' => 'pk_test_connect_platform', 'stripeAccountMode' => 'connect',
            'stripeEnvironment' => 'sandbox', 'stripeCurrency' => 'GBP', 'sandboxPlatformFallback' => false,
            'savedCardsEnabled' => false, 'paymentMethodConfigurationId' => null, 'sortPaymentMethodsFirst' => false,
        ], $availability['context']);
    }

    public function test_sandbox_blank_test_account_is_unavailable_and_never_falls_back_to_the_platform(): void
    {
        // Stripe's "blank test account": connected, charges not enabled yet.
        $this->connect('GBP', 'acct_blank', status: ['chargesEnabled' => false, 'cardPayments' => 'inactive', 'detailsSubmitted' => false]);

        try {
            app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'GBP');
            $this->fail('A connected account that cannot charge must not produce payment options.');
        } catch (StripeAccountUnavailableException $e) {
            $this->assertSame('charges_disabled', $e->reason);
        }
        $availability = $this->storefrontAvailability('GBP');
        $this->assertFalse($availability['available']);
        $this->assertSame('charges_disabled', $availability['reason']);
        $this->assertNull($availability['context']);

        // No payment can be created without the connected account, even on
        // the platform's test secret.
        Stripe::setApiKey('sk_test_connect_platform');
        try {
            app(StripeConnectedPaymentService::class)->createPaymentIntent(
                ['amount' => 2500, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa', 'confirm' => true],
                []
            );
            $this->fail('A platform PaymentIntent must not be created while Connect is enabled.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('connected Stripe account is required', $e->getMessage());
        }

        // A payment the former fallback already created on the platform test
        // account is still captured/refunded there; a connected-account
        // payment keeps its own account.
        $payment = $this->payment('pi_sandbox', null, 'GBP');
        $this->assertTrue(StripeConnectAccountResolver::isSandboxPlatformPayment($payment));
        Stripe::setApiKey('sk_live_other');
        $this->assertSame([], $this->connectedStripeOptions($payment));
        $this->assertSame('sk_test_connect_platform', Stripe::getApiKey());
        $this->assertSame(['stripe_account' => 'acct_blank'], $this->connectedStripeOptions($this->payment('pi_connected', 'acct_blank', 'GBP')));
    }

    public function test_live_mode_never_falls_back_and_rejects_an_account_with_charges_disabled(): void
    {
        $this->connect('GBP', 'acct_live', livemode: true, status: ['chargesEnabled' => false, 'cardPayments' => 'inactive']);

        try {
            app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'GBP');
            $this->fail('A live account with charges disabled must not take payments.');
        } catch (StripeAccountUnavailableException $e) {
            $this->assertSame('charges_disabled', $e->reason);
        }
        $this->assertSame('charges_disabled', $this->storefrontAvailability('GBP')['reason']);

        // No platform payment can be created with a live key either.
        Stripe::setApiKey('sk_live_connect_platform');
        $this->expectException(\RuntimeException::class);
        app(StripeConnectedPaymentService::class)->createPaymentIntent(['amount' => 2500, 'currency' => 'gbp'], []);
    }

    public function test_a_blank_account_is_unavailable_in_test_and_live_mode(): void
    {
        $this->stripeMethod();
        $blank = ['chargesEnabled' => false, 'cardPayments' => 'inactive'];
        $service = app(\App\Services\StripeCurrencyConnectionService::class);

        $service->connect(self::STORE_ID, 'GBP', $this->oauth('acct_switch'), $blank);
        $this->assertFalse($this->storefrontAvailability('GBP')['available']);

        $service->connect(self::STORE_ID, 'GBP', $this->oauth('acct_switch', livemode: true), $blank);
        $this->assertFalse($this->storefrontAvailability('GBP')['available']);
        $this->assertSame(1, StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->count());

        $service->connect(self::STORE_ID, 'GBP', $this->oauth('acct_switch'), $blank);
        $this->assertFalse($this->storefrontAvailability('GBP')['available']);
    }

    public function test_currencies_keep_independent_accounts_and_a_blank_one_is_never_replaced_by_the_platform(): void
    {
        $this->connect('GBP', 'acct_gb_blank', status: ['chargesEnabled' => false]);
        $this->connect('EUR', 'acct_eu_ready', status: $this->chargeable('EUR'));

        // The legacy flag no longer turns a platform fallback on.
        config(['services.stripe.connect.sandbox_platform_fallback' => true]);
        $this->assertSame('charges_disabled', $this->storefrontAvailability('GBP')['reason']);
        $this->assertSame(['connect', 'acct_eu_ready'], [
            $this->storefrontAvailability('EUR')['context']['stripeAccountMode'],
            $this->storefrontAvailability('EUR')['context']['stripeAccountId'],
        ]);
    }

    public function test_storefront_publishes_the_platform_key_of_each_connections_own_environment(): void
    {
        $this->connect('GBP', 'acct_gb_test', status: $this->chargeable('GBP'));
        $this->connect('EUR', 'acct_eu_live', livemode: true, status: $this->chargeable('EUR'));

        $gbp = $this->storefrontAvailability('GBP');
        $eur = $this->storefrontAvailability('EUR');
        $this->assertTrue($gbp['available']);
        $this->assertTrue($eur['available']);
        // Direct charges: platform key of the connection's environment plus
        // that currency's connected account.
        $this->assertSame(['acct_gb_test', 'pk_test_connect_platform', 'sandbox', 'connect'], [
            $gbp['context']['stripeAccountId'], $gbp['context']['publishableKey'],
            $gbp['context']['stripeEnvironment'], $gbp['context']['stripeAccountMode'],
        ]);
        $this->assertSame(['acct_eu_live', 'pk_live_connect_platform', 'live', 'connect'], [
            $eur['context']['stripeAccountId'], $eur['context']['publishableKey'],
            $eur['context']['stripeEnvironment'], $eur['context']['stripeAccountMode'],
        ]);

        // No secret key, OAuth access token or signing secret is published.
        $published = json_encode([$gbp, $eur]);
        foreach (['sk_test_', 'sk_live_', 'sk_access', 'whsec_', 'access_token'] as $secret) {
            $this->assertStringNotContainsString($secret, $published);
        }
    }

    public function test_a_platform_key_of_the_other_mode_is_never_published_or_charged(): void
    {
        $this->connect('GBP', 'acct_gb_test', status: $this->chargeable('GBP'));

        // STRIPE_SANDBOX_KEY unset: the sandbox key fell back to a live key.
        config(['services.stripe.connect.sandbox.key' => 'pk_live_wrong_mode']);
        $gbp = $this->storefrontAvailability('GBP');
        $this->assertFalse($gbp['available']);
        $this->assertSame('platform_keys_environment_mismatch', $gbp['reason']);
        $this->assertNull($gbp['context']);
        $overview = $this->dashboardCall('currencies')->getData(true);
        $this->assertNull(collect($overview['data']['currencies'])->firstWhere('currency', 'GBP')['stripe']['publishableKey']);
        $this->assertStringNotContainsString('pk_live_wrong_mode', json_encode($overview));

        // A live connection is never charged with a test secret.
        config([
            'services.stripe.connect.sandbox.key' => 'pk_test_connect_platform',
            'services.stripe.connect.live.secret' => 'sk_test_wrong_mode',
        ]);
        $this->connect('EUR', 'acct_eu_live', livemode: true, status: $this->chargeable('EUR'));
        try {
            app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'EUR');
            $this->fail('A live connection was prepared with a test secret.');
        } catch (StripeAccountUnavailableException $e) {
            $this->assertSame('platform_keys_environment_mismatch', $e->reason);
        }
        $this->assertSame('platform_keys_environment_mismatch', $this->storefrontAvailability('EUR')['reason']);
        // The sandbox currency is unaffected.
        $this->assertTrue($this->storefrontAvailability('GBP')['available']);
    }

    public function test_platform_mode_publishes_only_a_consistent_platform_key_pair(): void
    {
        config(['services.stripe.connect.connect_enabled' => false]);
        $this->stripeMethod();

        $usd = $this->storefrontAvailability('USD');
        $this->assertTrue($usd['available']);
        $this->assertSame([null, 'pk_test_legacy_platform', 'platform', 'sandbox'], [
            $usd['context']['stripeAccountId'], $usd['context']['publishableKey'],
            $usd['context']['stripeAccountMode'], $usd['context']['stripeEnvironment'],
        ]);

        // A test publishable key paired with a live secret: unusable.
        config(['services.stripe.secret' => 'sk_live_wrong_mode']);
        $this->assertSame('platform_keys_environment_mismatch', $this->storefrontAvailability('USD')['reason']);
        $this->assertNull($this->dashboardCall('currencies')->getData(true)['data']['platformPublishableKey']);
        $this->assertFalse(app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'USD')['active']);

        // Missing key: reported, never replaced by another key.
        config(['services.stripe.secret' => 'sk_test_legacy_platform', 'services.stripe.key' => null]);
        $this->assertSame('platform_publishable_key_missing', $this->storefrontAvailability('USD')['reason']);
    }

    // ------------------------------------------------------------------
    // Dashboard settings: validation and runtime values
    // ------------------------------------------------------------------

    public function test_settings_are_validated_and_resolved_for_the_currencys_account(): void
    {
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        $resolved = fn () => app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'GBP')['settings'];

        // Statement descriptor (statement_descriptor_suffix rules).
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['statementDescriptor' => '12345']])
            ->assertStatus(422)->assertJsonValidationErrors(['configuration.statementDescriptor']);
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['statementDescriptor' => 'SHOP*SALE']])
            ->assertStatus(422)->assertJsonValidationErrors(['configuration.statementDescriptor']);
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['statementDescriptor' => str_repeat('A', 23)]])
            ->assertStatus(422);

        $this->saveSettings(['currency' => 'GBP', 'configuration' => [
            'statementDescriptor' => 'ACME STORE',
            'transactionType' => 'authorize_capture',
            'createCustomerOnPaymentAttempt' => true,
            'sendReceiptEmail' => true,
            'savedCardsEnabled' => true,
            'sortPaymentMethodsFirst' => true,
            'adaptivePricingEnabled' => true,
        ]])->assertOk()
            // Applied (Checkout Sessions) with automatic capture.
            ->assertJsonPath('data.configuration.adaptivePricingEnabled', true)
            ->assertJsonMissingPath('data.unsupportedSettings.adaptivePricingEnabled')
            ->assertJsonPath('data.resolvedSettings.effective.adaptivePricing', true);

        $settings = $resolved();
        $this->assertSame('ACME STORE', $settings['statementDescriptor']);
        $this->assertSame('authorize_capture', $settings['transactionType']);
        $this->assertTrue($settings['createCustomerOnPaymentAttempt']);
        $this->assertTrue($settings['sendReceiptEmail']);
        $this->assertTrue($settings['savedCardsEnabled']);
        $this->assertTrue($settings['adaptivePricingEnabled']);
        $this->assertNull($settings['paymentMethodConfigurationId']);

        // Authorize-only keeps manual capture; Adaptive Pricing is then
        // reported as not applied instead of changing the capture method.
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['transactionType' => 'authorize_only']])->assertOk()
            ->assertJsonPath('data.unsupportedSettings.adaptivePricingEnabled', fn ($reason) => is_string($reason) && str_contains($reason, 'manual capture'))
            ->assertJsonPath('data.resolvedSettings.effective.adaptivePricingUnavailableReason', 'requires_authorize_capture');
        $this->assertFalse($resolved()['adaptivePricingEnabled']);
        $this->assertFalse($this->storefrontAvailability('GBP')['paymentOptions']['adaptivePricing']);
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['transactionType' => 'authorize_capture']])->assertOk();

        $context = $this->storefrontAvailability('GBP')['context'];
        $this->assertTrue($context['savedCardsEnabled']);
        $this->assertTrue($context['sortPaymentMethodsFirst']);

        // Test mode must match the connected account's environment.
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['testMode' => false]])->assertStatus(422);
    }

    public function test_payment_method_configuration_is_verified_on_the_currencys_account(): void
    {
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));

        // Belongs to one account, so a currency is required in Connect mode.
        $this->saveSettings(['configuration' => ['paymentMethodConfigurationId' => 'pmc_gb']])
            ->assertStatus(422)->assertJsonPath('errors', fn ($errors) => isset($errors['configuration.paymentMethodConfigurationId']));
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethodConfigurationId' => 'not-a-pmc']])
            ->assertStatus(422)->assertJsonValidationErrors(['configuration.paymentMethodConfigurationId']);

        // Not on this account.
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethodConfigurationId' => 'pmc_other']])
            ->assertStatus(422)->assertJsonPath('message', 'This payment method configuration does not exist on the Stripe account for this currency.');

        // Inactive.
        $this->stripeApi->on('GET', '/v1/payment_method_configurations/pmc_off', ['id' => 'pmc_off', 'object' => 'payment_method_configuration', 'active' => false]);
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethodConfigurationId' => 'pmc_off']])
            ->assertStatus(422)->assertJsonPath('message', 'This payment method configuration is not active in Stripe.');

        $this->stripeApi->on('GET', '/v1/payment_method_configurations/pmc_gb', ['id' => 'pmc_gb', 'object' => 'payment_method_configuration', 'active' => true]);
        $this->saveSettings(['currency' => 'GBP', 'configuration' => ['paymentMethodConfigurationId' => 'pmc_gb']])->assertOk();

        $reads = array_values(array_filter(
            array_keys($this->stripeApi->requests),
            fn ($i) => $this->stripeApi->requests[$i]['path'] === '/v1/payment_method_configurations/pmc_gb'
        ));
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($reads[0]));
        $this->assertSame('pmc_gb', app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'GBP')['settings']['paymentMethodConfigurationId']);
        $this->assertSame('pmc_gb', $this->storefrontAvailability('GBP')['context']['paymentMethodConfigurationId']);
        // Never applied to another currency's account.
        $this->connect('EUR', 'acct_eu', status: $this->chargeable('EUR'));
        $this->assertNull(app(StripePaymentSettingsResolver::class)->resolve(self::STORE_ID, 'EUR')['settings']['paymentMethodConfigurationId']);
    }

    public function test_unsaved_transaction_type_is_shown_as_the_authorize_only_checkout_uses(): void
    {
        $this->stripeMethod();

        $this->saveSettings([], method: 'show')
            ->assertOk()->assertJsonPath('data.configuration.transactionType', 'authorize_only');
    }

    // ------------------------------------------------------------------
    // Webhook settings
    // ------------------------------------------------------------------

    public function test_webhook_settings_give_this_stores_url_and_the_secret_is_verified_by_a_signed_event(): void
    {
        $this->stripeMethod();
        // The host of the dashboard request (saveWebhook), whatever APP_URL the .env has.
        $url = 'http://localhost/api/stripe/webhook/' . self::STORE_HASH . '/test';
        $events = config('stripe_payment.initial_webhook_events');
        $this->assertContains('charge.refunded', $events);

        $this->saveWebhook('test', ['signingSecret' => 'not_a_signing_secret', 'enabledEvents' => $events])
            ->assertStatus(422);
        $this->saveWebhook('test', ['enabledEvents' => ['customer.created']])->assertStatus(422);

        $this->saveWebhook('test', ['signingSecret' => self::WEBHOOK_SECRET, 'enabledEvents' => $events, 'isEnabled' => true])
            ->assertOk()
            ->assertJsonPath('data.endpointUrl', $url)
            ->assertJsonPath('data.notificationUrl', $url)
            ->assertJsonPath('data.isVerified', false)
            ->assertJsonPath('data.hasSigningSecret', true);

        $shown = $this->saveWebhook('test', [], method: 'show')->assertOk();
        $test = collect($shown->json('data'))->firstWhere('environment', 'test');
        $this->assertSame($url, $test['notificationUrl']);
        $this->assertSame([], $test['missingEvents']);
        $this->assertTrue($test['endpointUrlMatches']);
        $this->assertFalse($test['isVerified']);
        $this->assertStringNotContainsString(self::WEBHOOK_SECRET, $shown->getContent());
        $live = collect($shown->json('data'))->firstWhere('environment', 'live');
        $this->assertSame(url('/api/stripe/webhook/' . self::STORE_HASH . '/live'), $live['notificationUrl']);
        $this->assertSame($events, $live['missingEvents']);

        // The first event signed with the saved secret verifies it.
        $this->platformWebhook($this->event('evt_verify', 'charge.refunded', ['id' => 'ch_none', 'object' => 'charge']))->assertOk();
        $this->assertTrue((bool) DB::connection('tenant')->table('store_stripe_webhook_endpoints')->where('environment', 'test')->value('is_verified'));
    }

    // ------------------------------------------------------------------
    // Saved cards
    // ------------------------------------------------------------------

    public function test_saved_cards_are_listed_and_removed_only_for_their_own_shopper(): void
    {
        $this->savedCardsSchema();
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->update([
            'configuration' => ['payment_methods' => ['card' => true], 'saved_cards_enabled' => true],
        ]);
        $grace = $this->shopper('grace@example.test');
        $alan = $this->shopper('alan@example.test');
        $staff = $this->shopper('staff@example.test', role: 1);
        $elsewhere = $this->shopper('other@example.test', storeId: self::OTHER_STORE_ID);

        // No saved card yet.
        $this->savedCards($grace)->assertOk()->assertJsonPath('data.savedCardsEnabled', true)->assertJsonPath('data.paymentMethods', []);

        DB::connection('tenant')->table('stripe_customers')->insert([
            ['store_id' => self::STORE_ID, 'user_id' => $grace->id, 'account_key' => 'acct_gb', 'livemode' => false, 'stripe_customer_id' => 'cus_grace'],
            ['store_id' => self::STORE_ID, 'user_id' => $alan->id, 'account_key' => 'acct_gb', 'livemode' => false, 'stripe_customer_id' => 'cus_alan'],
        ]);
        $this->stripeApi->on('GET', '/v1/customers/cus_grace/payment_methods', ['object' => 'list', 'data' => [[
            'id' => 'pm_grace', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_grace',
            'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030, 'fingerprint' => 'fp_secret'],
        ]], 'has_more' => false]);

        $listed = $this->savedCards($grace)->assertOk()->assertJsonPath('data.paymentMethods', [[
            'id' => 'pm_grace', 'brand' => 'visa', 'last4' => '4242', 'expMonth' => 12, 'expYear' => 2030, 'wallet' => null,
        ]]);
        $this->assertStringNotContainsString('fp_secret', $listed->getContent());
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor(array_key_last($this->stripeApi->requests)));

        // Only this store's own customers.
        $this->savedCards($staff)->assertForbidden();
        $this->savedCards($elsewhere)->assertForbidden();

        // Another shopper's card is "not found" and never detached.
        $this->stripeApi->on('GET', '/v1/payment_methods/pm_grace', [
            'id' => 'pm_grace', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_grace',
        ]);
        $this->savedCards($alan, 'pm_grace')->assertNotFound();
        $this->assertEmpty(array_filter($this->stripeApi->requests, fn ($r) => str_ends_with($r['path'], '/detach')));

        $this->stripeApi->on('POST', '/v1/payment_methods/pm_grace/detach', ['id' => 'pm_grace', 'object' => 'payment_method', 'customer' => null]);
        $this->savedCards($grace, 'pm_grace')->assertOk()->assertJsonPath('status', true);
        $this->assertCount(1, array_filter($this->stripeApi->requests, fn ($r) => $r['path'] === '/v1/payment_methods/pm_grace/detach'));
    }

    public function test_switching_a_connection_between_sandbox_and_live_switches_the_published_key(): void
    {
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        $this->assertSame('pk_test_connect_platform', $this->storefrontAvailability('GBP')['context']['publishableKey']);

        // Reconnected in live mode: the live platform key, never the
        // previous environment's.
        StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->first()->update([
            'livemode' => true,
            'credentials' => ['stripe_user_id' => 'acct_gb', 'access_token' => 'sk_access', 'livemode' => true],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_gb')->update(['livemode' => true]);

        $live = $this->storefrontAvailability('GBP');
        $this->assertTrue($live['available']);
        $this->assertSame(['pk_live_connect_platform', 'live', 'acct_gb'], [
            $live['context']['publishableKey'], $live['context']['stripeEnvironment'], $live['context']['stripeAccountId'],
        ]);
        app(StripeConnectAccountResolver::class)->optionsForRequest($this->storeRequest(), true, 'GBP');
        $this->assertSame('sk_live_connect_platform', Stripe::getApiKey());
    }

    public function test_each_store_and_currency_gets_its_own_account_with_the_key_of_its_mode(): void
    {
        $this->connect('GBP', 'acct_store_one_gb', status: $this->chargeable('GBP'));
        $this->connect('EUR', 'acct_store_one_eu', livemode: true, status: $this->chargeable('EUR'));
        // The other store uses GBP too, on its own (live) account.
        StoreStripeCurrencyConnection::create([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_store_two_gb',
            'connection_type' => 'standard', 'livemode' => true, 'is_connected' => true, 'is_enabled' => true, 'is_configured' => true,
            'configuration' => ['payment_methods' => ['card' => true]], 'account_status' => $this->chargeable('GBP'),
            'credentials' => ['stripe_user_id' => 'acct_store_two_gb', 'access_token' => 'sk_access_two', 'livemode' => true],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::OTHER_STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_store_two_gb',
            'connection_type' => 'standard', 'livemode' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $gbp = $this->storefrontAvailability('GBP')['context'];
        $eur = $this->storefrontAvailability('EUR')['context'];
        $this->assertSame(['acct_store_one_gb', 'pk_test_connect_platform'], [$gbp['stripeAccountId'], $gbp['publishableKey']]);
        $this->assertSame(['acct_store_one_eu', 'pk_live_connect_platform'], [$eur['stripeAccountId'], $eur['publishableKey']]);
        $this->assertStringNotContainsString('acct_store_two_gb', json_encode([$gbp, $eur]));
    }

    public function test_dashboard_responses_never_expose_secret_keys_tokens_or_signing_secrets(): void
    {
        $this->connect('GBP', 'acct_gb', status: $this->chargeable('GBP'));
        $this->saveWebhook('test', ['signingSecret' => self::WEBHOOK_SECRET, 'enabledEvents' => config('stripe_payment.initial_webhook_events')])->assertOk();

        $responses = [
            $this->saveSettings([], method: 'show')->getContent(),
            $this->saveSettings(['currency' => 'GBP', 'configuration' => ['statementDescriptor' => 'ACME']])->getContent(),
            $this->saveWebhook('test', [], method: 'show')->getContent(),
            json_encode($this->dashboardCall('currencies')->getData(true)),
            json_encode($this->storefrontAvailability('GBP')),
        ];
        foreach ($responses as $body) {
            foreach (['sk_test_', 'sk_live_', 'sk_access', 'access_token', self::WEBHOOK_SECRET, 'whsec_'] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        }
    }

    private function saveSettings(array $body, string $method = 'update')
    {
        // GET: the body is the query (e.g. currency).
        $request = Request::create('/api/dashboard/payment-settings/stripe/configuration', $method === 'show' ? 'GET' : 'PUT', $body);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->first());
        $request->attributes->set('store_hash', self::STORE_HASH);
        $this->app->instance('request', $request);
        $controller = app(\App\Http\Controllers\api\Admin\StripePaymentSettingsController::class);

        try {
            $response = $method === 'show' ? $controller->showConfiguration($request) : $controller->updateConfiguration($request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $response = response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return $this->createTestResponse($response, $request);
    }

    private function saveWebhook(string $environment, array $body, string $method = 'update')
    {
        $request = Request::create('/api/dashboard/payment-settings/stripe/webhook/' . $environment, $method === 'show' ? 'GET' : 'PUT', $body);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->first());
        $request->attributes->set('store_hash', self::STORE_HASH);
        $this->app->instance('request', $request);
        $controller = app(\App\Http\Controllers\api\Admin\StripePaymentSettingsController::class);

        try {
            $response = $method === 'show' ? $controller->showWebhook() : $controller->saveWebhook($request, $environment);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $response = response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return $this->createTestResponse($response, $request);
    }

    private function savedCardsSchema(): void
    {
        Schema::connection('tenant')->create('users', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('store_id')->nullable(); $table->string('name')->nullable();
            $table->string('email'); $table->string('password')->nullable(); $table->integer('userRole')->default(2);
            $table->timestamps();
        });
        (require database_path('migrations/tenant/2026_12_03_200000_create_stripe_customers_table.php'))->up();
    }

    private function shopper(string $email, int $role = 2, int $storeId = self::STORE_ID): \App\Models\User
    {
        $id = DB::connection('tenant')->table('users')->insertGetId([
            'store_id' => $storeId, 'name' => $email, 'email' => $email, 'userRole' => $role,
        ]);

        return \App\Models\User::on('tenant')->findOrFail($id);
    }

    private function savedCards(\App\Models\User $user, ?string $removePaymentMethodId = null)
    {
        $path = '/api/web/stripe/saved-payment-methods' . ($removePaymentMethodId ? '/' . $removePaymentMethodId : '');
        $request = Request::create($path . '?currency=GBP', $removePaymentMethodId ? 'DELETE' : 'GET');
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('store_hash', self::STORE_HASH)->first());
        $this->app->instance('request', $request);
        $request->setUserResolver(fn () => $user);
        $controller = app(\App\Http\Controllers\api\Web\StripeSavedPaymentMethodController::class);

        return $this->createTestResponse(
            $removePaymentMethodId ? $controller->destroy($request, $removePaymentMethodId) : $controller->index($request),
            $request
        );
    }

    private function chargeable(string $currency): array
    {
        return ['chargesEnabled' => true, 'cardPayments' => 'active', 'supportedCurrencies' => [$currency]];
    }

    private function perCurrencySettings(array $currencySettings): void
    {
        DB::connection('tenant')->table('store_payment_methods')->where('store_id', self::STORE_ID)->where('method_code', 'stripe')
            ->update(['configuration' => json_encode(['currencySettings' => $currencySettings])]);
    }

    private function stripeSettings(): array
    {
        return \App\Models\StorePaymentMethod::forStore(self::STORE_ID)->where('method_code', 'stripe')->first()->configuration ?? [];
    }

    private function storefrontAvailability(string $currency): array
    {
        return app(\App\Http\Controllers\api\Web\StorefrontPaymentMethodController::class)
            ->stripeAvailability($this->storeRequest(), self::STORE_ID, $currency);
    }

    /**
     * Adds stores whose primary keys collide with other stores' store IDs:
     * - primary key 20 (= store 2's store ID) with store ID 30;
     * - primary key 10 (= store 1's store ID) with no store ID at all.
     */
    private function overlappingStores(): void
    {
        Schema::connection('central')->table('stores', fn (Blueprint $table) => $table->string('tenant_database')->nullable());
        $stores = DB::connection('central')->table('stores');
        $stores->clone()->where('id', 1)->update(['tenant_database' => 'tenant_store_one']);
        $stores->clone()->where('id', 2)->update(['tenant_database' => 'tenant_store_two']);
        $stores->clone()->insert([
            ['id' => self::OTHER_STORE_ID, 'store_hash' => self::OVERLAP_HASH, 'legacy_store_id' => 30, 'tenant_database' => 'tenant_store_overlap'],
            ['id' => self::STORE_ID, 'store_hash' => self::NO_LEGACY_HASH, 'legacy_store_id' => null, 'tenant_database' => 'tenant_store_nolegacy'],
        ]);
    }

    private function requestFor(string $storeHash, array $input = []): Request
    {
        $request = Request::create('/api/dashboard/stripe/connect', 'POST', $input);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('store_hash', $storeHash)->first());
        $this->app->instance('request', $request);

        return $request;
    }

    private function storeCurrencyUniqueMigration(): object
    {
        return require database_path('migrations/central/2026_12_02_000002_add_store_currency_unique_to_stripe_currency_accounts.php');
    }

    private function oauth(string $accountId, bool $livemode = false): array
    {
        return ['stripe_user_id' => $accountId, 'access_token' => 'sk_' . $accountId, 'livemode' => $livemode];
    }

    /** [tenant rows, central rows] for this store's currency. */
    private function recordCounts(string $currency): array
    {
        return [
            StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->count(),
            DB::connection('central')->table('stripe_currency_accounts')->where('store_id', self::STORE_ID)->where('currency', $currency)->count(),
        ];
    }

    private function buildSchema(): void
    {
        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('store_hash')->unique();
            $table->unsignedBigInteger('legacy_store_id')->nullable()->unique();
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
            $table->json('enabled_events')->nullable(); $table->boolean('is_verified')->default(false);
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
            'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $accountId,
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
            'id' => $id, 'object' => 'event', 'type' => $type, 'livemode' => false, 'created' => now()->timestamp,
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
