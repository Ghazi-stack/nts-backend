<?php

namespace Tests\Feature\Mysql;

use App\Services\FedEx\ShippingRateService;
use App\Services\StripeCheckoutSessionWebhook;
use App\Services\TenantCredentialResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\Stripe;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Stripe Checkout Session recovery and webhook idempotency on the real
 * MySQL schema (finding 10 and webhook retries of the order/payment audit):
 *  - a paid session that does not match its pending checkout is recorded and
 *    its payment released exactly once, only when Stripe proves it belongs
 *    to this checkout; otherwise it is kept for manual review;
 *  - duplicate or retried checkout.session.* / payment_intent.* events and a
 *    webhook racing the browser completion never create two orders.
 * Stripe is the real SDK with a fake HTTP client; nothing leaves the machine.
 *
 * @group mysql
 */
class StripeCheckoutRecoveryTest extends MysqlIntegrationTestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 4;

    private HookedStripeHttpClient $stripeApi;
    private int $gbpId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => true,
            'services.stripe.secret' => 'sk_test_legacy_platform',
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_connect_platform',
            'services.stripe.connect.sandbox.key' => 'pk_test_connect_platform',
            'services.stripe.connect.webhook_secret' => 'whsec_test_connect',
            'app.debug' => false,
            'mail.admin_notification_address' => null,
        ]);
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID,
            'name' => 'Test store', 'provisioning_status' => 'active', 'base_url' => 'https://shop.example.test',
            'tenant_database' => DB::connection('tenant')->getDatabaseName(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldReceive('getCheckoutShippingRates')->andReturn(['success' => true, 'rates' => [[
            'method_id' => 1, 'service_type' => 'GROUND', 'display_name' => 'Ground', 'total_charge' => 0.0,
        ]]]);
        $this->app->instance(ShippingRateService::class, $shipping);

        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID,
            'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->currency('USD', true);
        $this->gbpId = $this->currency('GBP');
        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25.00,
            'current_stock' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'stripe', 'category' => 'online',
            'display_name' => 'Stripe', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \App\Models\StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_gb',
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true,
            'configuration' => ['transaction_type' => 'authorize_capture', 'payment_methods' => ['card' => true]],
            'account_status' => ['chargesEnabled' => true, 'cardPayments' => 'active', 'supportedCurrencies' => ['GBP']],
            'credentials' => ['stripe_user_id' => 'acct_gb', 'access_token' => 'tok_connected', 'livemode' => false],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            'store_id' => self::STORE_ID, 'currency' => 'GBP', 'stripe_account_id' => 'acct_gb',
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->stripeApi = new HookedStripeHttpClient();
        ApiRequestor::setHttpClient($this->stripeApi);
        $this->stripeApi
            ->on('POST', '/v1/checkout/sessions', [
                'id' => 'cs_test_1', 'object' => 'checkout.session', 'client_secret' => 'cs_test_1_secret_abc', 'expires_at' => time() + 86400,
            ])
            ->on('GET', '/v1/charges/ch_pi_gb', ['id' => 'ch_pi_gb', 'object' => 'charge', 'outcome' => ['risk_level' => 'normal', 'risk_score' => 12]])
            ->on('GET', '/v1/payment_methods/pm_card', ['id' => 'pm_card', 'object' => 'payment_method', 'type' => 'card', 'billing_details' => ['address' => []]]);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
    }

    // ------------------------------------------- finding 10: mismatch recovery

    public function test_mismatched_paid_session_is_refunded_once_and_every_retry_reports_the_same_outcome(): void
    {
        $this->createSession()->assertOk();
        // Paid on Stripe, but the PaymentIntent charged another amount.
        $this->paidSession(intentAmount: 3000);
        $this->stripeApi->on('POST', '/v1/refunds', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded', 'payment_intent' => 'pi_gb']);

        $first = $this->completeSession()->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('reason', 'amount_mismatch')
            ->assertJsonPath('paymentReleaseStatus', 'refunded');

        [$index, $refund] = $this->stripeRequestTo('POST', '/v1/refunds');
        $this->assertSame('pi_gb', $refund['params']['payment_intent']);
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame('release_refund_pi_gb', $this->headerOf($refund, 'Idempotency-Key'));

        $pending = DB::table('stripe_checkout_sessions')->first();
        $this->assertSame(['failed', 'amount_mismatch', 'pi_gb', 'refunded', 're_1'], [
            $pending->status, $pending->failure_reason, $pending->payment_intent_id,
            $pending->payment_release_status, $pending->payment_release_reference,
        ]);
        $this->assertNotNull($pending->payment_released_at);
        $this->assertNull($pending->payload);
        $details = json_decode($pending->payment_release_details, true);
        $this->assertSame(['cs_test_1', 'acct_gb', 2500, 3000], [
            $details['stripeSessionId'], $details['stripeAccountId'], $details['expectedAmount'], $details['paymentIntentAmount'],
        ]);

        // Browser retry, webhook (and its redelivery), status page: the same
        // final state, no second refund, never an order.
        $requestsBefore = count($this->stripeApi->requests);
        $this->assertSame($first->json(), $this->completeSession()->assertStatus(422)->json());
        $this->assertSame(count($this->stripeApi->requests), $requestsBefore, 'A settled mismatch must not call Stripe again.');
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject())->assertOk();
        $this->signedConnectWebhook('checkout.session.async_payment_succeeded', $this->sessionObject(), 'evt_cs_async')->assertOk();
        $this->signedConnectWebhook('checkout.session.expired', $this->sessionObject(['status' => 'expired']), 'evt_cs_expired')->assertOk();
        $this->sessionStatus()->assertOk()
            ->assertJsonPath('data.checkoutStatus', 'failed')
            ->assertJsonPath('data.reason', 'amount_mismatch')
            ->assertJsonPath('data.paymentReleaseStatus', 'refunded')
            ->assertJsonPath('data.orderCreated', false);

        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/refunds'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb/cancel'));
        $this->assertSame([0, 0, 10], [DB::table('orders')->count(), DB::table('payments')->count(), (int) DB::table('products')->value('current_stock')]);
        $this->assertSame('refunded', DB::table('stripe_checkout_sessions')->value('payment_release_status'));
        $this->assertSame('failed', DB::table('stripe_checkout_sessions')->value('status'));
    }

    public function test_mismatched_authorization_is_canceled_not_refunded(): void
    {
        $this->stripeSettings(['transaction_type' => 'authorize_only']);
        $this->createSession()->assertOk();
        $this->paidSession(['payment_status' => 'unpaid', 'amount_total' => 2600], 'requires_capture');
        $this->stripeApi->on('POST', '/v1/payment_intents/pi_gb/cancel', $this->sessionIntent('canceled'));

        $this->completeSession()->assertStatus(422)
            ->assertJsonPath('reason', 'amount_mismatch')
            ->assertJsonPath('paymentReleaseStatus', 'canceled');

        [$index, $cancel] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb/cancel');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame('release_cancel_pi_gb', $this->headerOf($cancel, 'Idempotency-Key'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/refunds'));

        // The webhook arriving afterwards changes nothing.
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(['payment_status' => 'unpaid', 'amount_total' => 2600]))->assertOk();
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb/cancel'));
        $this->assertSame(['failed', 'canceled', 'pi_gb'], [
            DB::table('stripe_checkout_sessions')->value('status'),
            DB::table('stripe_checkout_sessions')->value('payment_release_status'),
            DB::table('stripe_checkout_sessions')->value('payment_release_reference'),
        ]);
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_session_pointing_at_another_checkout_is_kept_for_manual_review_and_never_refunded(): void
    {
        $this->createSession()->assertOk();
        // The session's metadata names another pending checkout.
        $this->paidSession(['metadata' => ['storeId' => (string) self::STORE_ID, 'pendingCheckoutId' => 'another-checkout']]);
        $this->stripeApi->on('POST', '/v1/refunds', ['id' => 're_never', 'object' => 'refund']);

        $this->completeSession()->assertStatus(422)
            ->assertJsonPath('reason', 'session_mismatch')
            ->assertJsonPath('paymentReleaseStatus', 'manual_review');
        $this->completeSession()->assertStatus(422)->assertJsonPath('paymentReleaseStatus', 'manual_review');

        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/refunds'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb/cancel'));
        $pending = DB::table('stripe_checkout_sessions')->first();
        $this->assertSame(['failed', 'session_mismatch', 'manual_review', 'pi_gb'], [
            $pending->status, $pending->failure_reason, $pending->payment_release_status, $pending->payment_intent_id,
        ]);
        $this->assertContains('session_metadata', json_decode($pending->payment_release_details, true)['failedChecks']);
        // Kept for support (contact details) and never pruned.
        $this->assertNotNull($pending->payload);
        DB::table('stripe_checkout_sessions')->update(['expires_at' => now()->subDays(3)]);
        app(\App\Services\StripeCheckoutSessionService::class)->prune(self::STORE_ID);
        $this->assertSame(1, DB::table('stripe_checkout_sessions')->count());
    }

    public function test_intent_whose_ownership_cannot_be_proven_is_not_refunded(): void
    {
        $this->createSession()->assertOk();
        // Amount mismatch, and the intent's own metadata names another checkout.
        $this->paidSession(intentAmount: 3000, intentMetadata: ['storeId' => (string) self::STORE_ID, 'pendingCheckoutId' => 'someone-else']);
        $this->stripeApi->on('POST', '/v1/refunds', ['id' => 're_never', 'object' => 'refund']);

        $this->completeSession()->assertStatus(422)
            ->assertJsonPath('reason', 'amount_mismatch')
            ->assertJsonPath('paymentReleaseStatus', 'manual_review');

        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/refunds'));
        $details = json_decode(DB::table('stripe_checkout_sessions')->value('payment_release_details'), true);
        $this->assertSame(['payment_intent_metadata'], $details['failedChecks']);
    }

    public function test_failed_release_is_retried_by_the_webhook_with_the_same_idempotency_key(): void
    {
        $this->createSession()->assertOk();
        $this->paidSession(intentAmount: 3000);
        $this->stripeApi->on('POST', '/v1/refunds', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down.']], 500);

        $this->completeSession()->assertStatus(422)->assertJsonPath('paymentReleaseStatus', 'release_failed');
        $this->assertSame(['pending', 'release_failed'], [
            DB::table('stripe_checkout_sessions')->value('status'),
            DB::table('stripe_checkout_sessions')->value('payment_release_status'),
        ]);

        // The webhook fails too: Stripe redelivers it.
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_retry')->assertStatus(500);

        // Stripe recovers; the redelivered event releases the payment.
        $this->stripeApi->on('POST', '/v1/refunds', ['id' => 're_2', 'object' => 'refund', 'status' => 'succeeded']);
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_retry')->assertOk();
        $this->completeSession()->assertStatus(422)->assertJsonPath('paymentReleaseStatus', 'refunded');

        $keys = array_values(array_map(
            fn ($request) => $this->headerOf($request, 'Idempotency-Key'),
            array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/refunds')
        ));
        $this->assertSame(['release_refund_pi_gb', 'release_refund_pi_gb', 'release_refund_pi_gb'], $keys);
        $this->assertSame(['failed', 'refunded', 're_2'], [
            DB::table('stripe_checkout_sessions')->value('status'),
            DB::table('stripe_checkout_sessions')->value('payment_release_status'),
            DB::table('stripe_checkout_sessions')->value('payment_release_reference'),
        ]);
        $this->assertSame(0, DB::table('orders')->count());
    }

    // --------------------------------------- webhook retries and duplicate events

    public function test_duplicate_session_and_payment_intent_events_create_one_order(): void
    {
        $this->createSession()->assertOk();
        $this->paidSession();

        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_dup')->assertOk()->assertJsonMissingPath('duplicate');
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_dup')->assertOk()->assertJsonPath('duplicate', true);
        // A different event for the same session, then the browser.
        $this->signedConnectWebhook('checkout.session.async_payment_succeeded', $this->sessionObject(), 'evt_dup_async')->assertOk();
        $orderNumber = DB::table('orders')->value('order_number');
        $this->completeSession()->assertOk()
            ->assertJsonPath('message', 'Order already placed successfully.')
            ->assertJsonPath('order_number', $orderNumber);

        // payment_intent.* for the recorded payment, delivered twice.
        $intentEvent = $this->sessionIntent('succeeded');
        $this->signedConnectWebhook('payment_intent.succeeded', $intentEvent, 'evt_pi_dup')->assertOk();
        $this->signedConnectWebhook('payment_intent.succeeded', $intentEvent, 'evt_pi_dup')->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame([1, 1, 9], [DB::table('orders')->count(), DB::table('payments')->count(), (int) DB::table('products')->value('current_stock')]);
        $this->assertSame('completed', DB::table('payments')->value('payment_status'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/refunds'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb/cancel'));
    }

    public function test_webhook_completing_the_order_while_the_browser_completes_it_creates_one_order(): void
    {
        $this->createSession()->assertOk();
        $this->paidSession();
        $centralStore = DB::connection('central')->table('stores')->where('id', 1)->first();
        $outcome = null;

        // The webhook arrives after the browser verified the payment with
        // Stripe and before it takes the pending-checkout lock.
        $this->stripeApi->hooks['GET /v1/payment_intents/pi_gb'] = function () use ($centralStore, &$outcome) {
            $event = \Stripe\Event::constructFrom([
                'id' => 'evt_race', 'object' => 'event', 'type' => 'checkout.session.completed',
                'account' => 'acct_gb', 'livemode' => false, 'data' => ['object' => $this->sessionObject()],
            ]);
            $outcome = app(StripeCheckoutSessionWebhook::class)->handle($event, self::STORE_ID, $centralStore, 'acct_gb');
        };

        $browser = $this->completeSession()->assertOk()
            ->assertJsonPath('message', 'Order already placed successfully.');

        $this->assertSame('order_created', $outcome);
        $this->assertSame((string) DB::table('orders')->value('order_number'), (string) $browser->json('order_number'));
        $this->assertSame([1, 1, 9], [DB::table('orders')->count(), DB::table('payments')->count(), (int) DB::table('products')->value('current_stock')]);
        $this->assertSame('completed', DB::table('stripe_checkout_sessions')->value('status'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/refunds'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb/cancel'));

        // And the webhook's own delivery afterwards is a no-op.
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_race')->assertOk();
        $this->assertSame(1, DB::table('orders')->count());
    }

    // ------------------------------------------------------------------ helpers

    private function paidSession(array $sessionOverrides = [], string $intentStatus = 'succeeded', int $intentAmount = 2500, ?array $intentMetadata = null): void
    {
        $intent = $this->sessionIntent($intentStatus, $intentAmount, $intentMetadata);
        $this->stripeApi
            ->on('GET', '/v1/checkout/sessions/cs_test_1', $this->sessionObject($sessionOverrides))
            ->on('GET', '/v1/payment_intents/pi_gb', $intent)
            ->on('POST', '/v1/payment_intents/pi_gb', $intent);
    }

    private function sessionIntent(string $status, int $amount = 2500, ?array $metadata = null): array
    {
        return [
            'id' => 'pi_gb', 'object' => 'payment_intent', 'status' => $status, 'amount' => $amount,
            'currency' => 'gbp', 'payment_method' => 'pm_card', 'livemode' => false,
            'client_secret' => 'pi_gb_secret',
            'latest_charge' => in_array($status, ['requires_capture', 'succeeded'], true) ? 'ch_pi_gb' : null,
            // payment_intent_data.metadata of the Checkout Session.
            'metadata' => $metadata ?? [
                'storeId' => (string) self::STORE_ID,
                'pendingCheckoutId' => $this->pendingReference(),
                'checkoutType' => 'checkout_session',
            ],
        ];
    }

    private function sessionObject(array $overrides = []): array
    {
        return array_replace([
            'id' => 'cs_test_1', 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'paid',
            'amount_total' => 2500, 'currency' => 'gbp', 'payment_intent' => 'pi_gb', 'livemode' => false,
            'metadata' => ['storeId' => (string) self::STORE_ID, 'pendingCheckoutId' => $this->pendingReference()],
        ], $overrides);
    }

    private function pendingReference(): string
    {
        return (string) DB::table('stripe_checkout_sessions')->where('stripe_session_id', 'cs_test_1')->value('reference');
    }

    private function stripeSettings(array $configuration): void
    {
        $connection = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->firstOrFail();
        $connection->update(['configuration' => array_replace($connection->configuration ?? [], $configuration)]);
    }

    private function createSession()
    {
        return $this->postJson('/api/web/checkout/stripe-session', [
            'paymentMethodId' => '',
            'paymentMethod' => 'Stripe',
            'paymentMethodCode' => 'stripe',
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
            'email' => 'ada@example.test',
            'addressLine1' => '1 Test Street',
            'city' => 'London',
            'state' => 'LDN',
            'zip' => 'N1',
            'country' => 'GB',
            'isMultiAddress' => false,
            'amount' => 2500,
            'method_id' => 1,
            'service_type' => 'GROUND',
            'destination' => ['country_code' => 'GB'],
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1],
            'currency' => 'GBP',
            'stripeCurrency' => 'GBP',
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test']);
    }

    private function completeSession()
    {
        return $this->postJson('/api/web/orders/place-order', [
            'checkoutSessionId' => 'cs_test_1', 'email' => 'ada@example.test', 'paymentMethodId' => '',
        ], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test']);
    }

    private function sessionStatus()
    {
        return $this->getJson('/api/web/checkout/stripe-session/cs_test_1', [
            'X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test',
        ]);
    }

    private function signedConnectWebhook(string $type, array $object, string $eventId = 'evt_cs_1')
    {
        $payload = json_encode([
            'id' => $eventId, 'object' => 'event', 'type' => $type, 'account' => 'acct_gb', 'livemode' => false,
            'created' => time(), 'data' => ['object' => $object],
        ]);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, 'whsec_test_connect');

        return $this->call('POST', '/api/stripe/connect/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload);
    }

    private function stripeRequestCount(string $method, string $path): int
    {
        return count(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path));
    }

    /** @return array{0: int, 1: array} the last request to this route */
    private function stripeRequestTo(string $method, string $path): array
    {
        $found = null;
        foreach ($this->stripeApi->requests as $i => $request) {
            if ($request['method'] === $method && $request['path'] === $path) {
                $found = [$i, $request];
            }
        }
        if ($found === null) {
            $this->fail("No Stripe request {$method} {$path}.");
        }

        return $found;
    }

    private function headerOf(array $request, string $name): ?string
    {
        foreach ($request['headers'] as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }

    private function currency(string $code, bool $default = false): int
    {
        return DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $code,
            'exchange_rate' => 1, 'decimal_places' => 2, 'enabled' => true,
            'is_default' => $default, 'is_transactional' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

/** Fake Stripe client that can run a callback once, just before a route answers. */
class HookedStripeHttpClient extends FakeStripeHttpClient
{
    /** @var array<string, callable> "METHOD /path" => callback, run once */
    public array $hooks = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $key = strtoupper($method) . ' ' . parse_url($absUrl, PHP_URL_PATH);
        if (isset($this->hooks[$key])) {
            $hook = $this->hooks[$key];
            unset($this->hooks[$key]);
            $hook();
        }

        return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
    }
}
