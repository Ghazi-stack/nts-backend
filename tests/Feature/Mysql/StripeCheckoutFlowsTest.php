<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use App\Services\StripeWebhookEventLedger;
use App\Services\FedEx\ShippingRateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\Stripe;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * End-to-end payment flows on the real MySQL schema:
 *  - storefront POST /api/web/orders/place-order (full HTTP route);
 *  - dashboard existing-customer and new-customer manual orders (controller
 *    actions invoked directly; auth/permission middleware is not exercised).
 * Stripe is the real SDK with FakeStripeHttpClient; no request leaves the
 * machine.
 *
 * @group mysql
 */
class StripeCheckoutFlowsTest extends MysqlIntegrationTestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 4;

    private FakeStripeHttpClient $stripeApi;
    private int $usdId;
    private int $gbpId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
            'services.stripe.secret' => 'sk_test_legacy_platform',
            'services.stripe.key' => 'pk_test_legacy_platform',
            'services.stripe.connect.sandbox.secret' => 'sk_test_connect_platform',
            'services.stripe.connect.sandbox.key' => 'pk_test_connect_platform',
            'app.debug' => false,
            'mail.admin_notification_address' => null,
        ]);
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID,
            'name' => 'Test store', 'provisioning_status' => 'active',
            'tenant_database' => DB::connection('tenant')->getDatabaseName(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldReceive('withinQuote')->andReturnUsing(fn (callable $work) => $work());
        $shipping->shouldReceive('getCheckoutShippingRates')
            ->byDefault()
            ->andReturn(['success' => true, 'rates' => [[
                'method_id' => 1,
                'service_type' => 'GROUND',
                'display_name' => 'Ground',
                'total_charge' => 0.0,
            ]]]);
        $this->app->instance(ShippingRateService::class, $shipping);

        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID,
            'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->usdId = $this->currency('USD', default: true);
        $this->gbpId = $this->currency('GBP');
        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25.00,
            'current_stock' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->stripeApi = new FakeStripeHttpClient();
        ApiRequestor::setHttpClient($this->stripeApi);
        // Every intent below has a latest_charge, as real confirmed intents do.
        foreach (['pi_ok', 'pi_gb', 'pi_3ds', 'pi_once', 'pi_held', 'pi_dash', 'pi_dash3ds', 'pi_server', 'pi_new3ds', 'pi_newok', 'pi_cap', 'pi_us', 'pi_billing', 'pi_again'] as $intentId) {
            $this->stripeApi->on('GET', "/v1/charges/ch_{$intentId}", [
                'id' => "ch_{$intentId}", 'object' => 'charge',
                'outcome' => ['risk_level' => 'normal', 'risk_score' => 12],
            ]);
        }
    }

    /** GET of the connected account or a CountrySpec: platform reads, never a payment call. */
    private function isPlatformAccountRead(int $index, string $accountId): bool
    {
        $request = $this->stripeApi->requests[$index];

        return $request['method'] === 'GET'
            && ($request['path'] === '/v1/accounts/' . $accountId || str_starts_with($request['path'], '/v1/country_specs/'))
            && $this->stripeApi->stripeAccountHeaderFor($index) === null;
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
    }

    public function test_stripe_webhook_claims_block_concurrent_processing_and_recover_after_owner_release(): void
    {
        $event = (object) ['id' => 'evt_claim_recovery', 'type' => 'payment_intent.succeeded', 'livemode' => false];
        $owner = app(StripeWebhookEventLedger::class);
        $competitor = app(StripeWebhookEventLedger::class);

        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $owner->claim(self::STORE_ID, $event, 'platform'));
        $this->assertSame(StripeWebhookEventLedger::IN_PROGRESS, $competitor->claim(self::STORE_ID, $event, 'platform'));
        $this->assertTrue($owner->release(self::STORE_ID, $event->id));

        $recovery = app(StripeWebhookEventLedger::class);
        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $recovery->claim(self::STORE_ID, $event, 'platform'));
        $this->assertTrue($recovery->markProcessed(self::STORE_ID, $event->id));
        $this->assertSame(StripeWebhookEventLedger::DUPLICATE, app(StripeWebhookEventLedger::class)->claim(self::STORE_ID, $event, 'platform'));

        $abandoned = (object) ['id' => 'evt_claim_abandoned', 'type' => 'payment_intent.succeeded', 'livemode' => false];
        DB::table('stripe_webhook_events')->insert([
            'store_id' => self::STORE_ID,
            'event_id' => $abandoned->id,
            'event_type' => $abandoned->type,
            'livemode' => false,
            'source' => 'platform',
            'claim_token' => 'orphaned-worker-token',
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ]);
        $recovery = app(StripeWebhookEventLedger::class);
        $this->assertSame(StripeWebhookEventLedger::CLAIMED, $recovery->claim(self::STORE_ID, $abandoned, 'platform'));
        $this->assertTrue($recovery->markProcessed(self::STORE_ID, $abandoned->id));
    }

    // ================================================================
    // Storefront place-order
    // ================================================================

    public function test_legacy_checkout_uses_the_platform_account_and_records_the_order(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture'));

        $response = $this->placeOrder()->assertOk()->assertJsonPath('status', true);

        $this->assertSame('1001', $response->json('orderNumber'));
        foreach (array_keys($this->stripeApi->requests) as $i) {
            $this->assertNull($this->stripeApi->stripeAccountHeaderFor($i), 'Legacy mode must not send Stripe-Account.');
            $this->assertSame('Bearer sk_test_legacy_platform', $this->stripeApi->authorizationFor($i));
        }
        $payment = DB::table('payments')->first();
        $this->assertSame('pi_ok', $payment->stripe_session_id);
        $this->assertNull($payment->stripe_account_id);
        $this->assertSame('authorized', $payment->payment_status);
        $this->assertSame('guest-session-from-test', DB::table('orders')->value('session_id'));
        $this->assertSame('Awaiting Payment', DB::table('orders')->value('status'));
        $this->assertSame(9, (int) DB::table('products')->value('current_stock'));
    }

    public function test_dynamic_checkout_uses_the_currencys_connected_account_for_every_call(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertOk()->assertJsonPath('status', true);

        foreach (array_keys($this->stripeApi->requests) as $i) {
            // The after-response eligibility check reads the connected
            // account itself (and its country's currencies) as the platform,
            // read-only; every checkout call is made on the connected account.
            if ($this->isPlatformAccountRead($i, 'acct_gb')) {
                $this->assertSame('Bearer sk_test_connect_platform', $this->stripeApi->authorizationFor($i));
                continue;
            }
            $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($i));
            $this->assertSame('Bearer sk_test_connect_platform', $this->stripeApi->authorizationFor($i));
        }
        $payment = DB::table('payments')->first();
        $this->assertSame('acct_gb', $payment->stripe_account_id);
        $this->assertSame('GBP', $payment->stripe_currency);
        $this->assertSame(0, (int) $payment->stripe_livemode);
    }

    public function test_capture_and_refund_use_the_payments_saved_connected_account(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\RealtimeStatsUpdated::class]);
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_cap', 'requires_capture', 'gbp'));
        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertOk();
        $this->stripeApi->requests = [];

        // Capture (dashboard): the read and the capture both on acct_gb.
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_cap', $this->intent('pi_cap', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_cap/capture', array_merge($this->intent('pi_cap', 'succeeded', 'gbp'), ['amount_received' => 2500]));
        $captureRequest = Request::create('/api/dashboard/stripe/capture', 'POST', ['payment_intent_id' => 'pi_cap']);
        $captureRequest->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $captureRequest);
        $capture = app(\App\Http\Controllers\api\Web\StripePaymentController::class)->capturePayment($captureRequest);

        $this->assertSame(200, $capture->status(), $capture->getContent());
        $this->assertSame('completed', DB::table('payments')->value('payment_status'));
        $this->assertSame('Awaiting Fulfillment', DB::table('orders')->value('status'));
        $this->assertNotEmpty($this->stripeApi->requests);
        foreach (array_keys($this->stripeApi->requests) as $i) {
            $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($i), 'Capture request ' . $i . ' lost the account context.');
        }

        // Refund (dashboard), even after GBP is reconnected elsewhere.
        DB::connection('central')->table('stripe_currency_accounts')->update(['is_active' => false]);
        $this->stripeApi->requests = [];
        $this->stripeApi->on('POST', '/v1/refunds', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded']);
        // The refund endpoint takes the public order id (the order number).
        $orderNumber = (string) DB::table('orders')->value('order_number');
        $refund = app(OrderController::class)->refund($orderNumber);

        $this->assertSame(200, $refund->status(), $refund->getContent());
        $this->assertSame('refunded', DB::table('payments')->value('payment_status'));
        $this->assertSame('/v1/refunds', $this->stripeApi->requests[0]['path']);
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor(0));
    }

    public static function captureStatusEmailSettings(): array
    {
        return [
            'settings never saved' => [null, 1],
            'Awaiting Fulfillment on' => [['Awaiting Fulfillment'], 1],
            'Awaiting Fulfillment off' => [['Shipped'], 0],
        ];
    }

    /**
     * A capture emails the customer once, and only when the store's Order
     * notifications settings allow it.
     *
     * @dataProvider captureStatusEmailSettings
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('captureStatusEmailSettings')]
    public function test_capture_sends_the_status_email_at_most_once(?array $statuses, int $expectedEmails): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\RealtimeStatsUpdated::class]);
        // The email links to the store.
        DB::connection('central')->table('stores')->where('id', 1)->update(['base_url' => 'shop.example.test']);
        if ($statuses !== null) {
            DB::table('order_notification_settings')->insert([
                'store_id' => self::STORE_ID, 'email_enabled' => false,
                'notify_on_statuses' => json_encode($statuses),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_cap', 'requires_capture'));
        $this->placeOrder()->assertOk();

        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_cap', $this->intent('pi_cap', 'requires_capture'))
            ->on('POST', '/v1/payment_intents/pi_cap/capture', array_merge($this->intent('pi_cap', 'succeeded'), ['amount_received' => 2500]));
        $captureRequest = Request::create('/api/dashboard/stripe/capture', 'POST', ['payment_intent_id' => 'pi_cap']);
        $captureRequest->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $captureRequest);
        $capture = app(\App\Http\Controllers\api\Web\StripePaymentController::class)->capturePayment($captureRequest);

        $this->assertSame(200, $capture->status(), $capture->getContent());
        $this->assertSame('Awaiting Fulfillment', DB::table('orders')->value('status'));
        Mail::assertSent(\App\Mail\OrderStatusUpdatedMail::class, $expectedEmails);
        $this->assertSame($expectedEmails, DB::table('order_timelines')->where('title', 'Status update email sent')->count());
    }

    // ------------------------------------------- ECOMAPI-05/08/19/20 regressions

    private function idempotencyKeyOf(string $method, string $path): ?string
    {
        foreach ($this->stripeApi->requests as $request) {
            if ($request['method'] !== $method || $request['path'] !== $path) continue;
            foreach ($request['headers'] as $header) {
                if (stripos($header, 'Idempotency-Key:') === 0) {
                    return trim(substr($header, strlen('Idempotency-Key:')));
                }
            }
        }

        return null;
    }

    public function test_a_client_supplied_manual_discount_is_never_charged(): void
    {
        $this->stripeApi->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'));

        // The shopper deducts a self-chosen discount: the server ignores it,
        // so the totals disagree and nothing is created or charged.
        $this->placeOrder(['manualDiscount' => 20, 'amount' => 500])
            ->assertStatus(422)
            ->assertJsonPath('calculated', 2500);

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertNull($this->idempotencyKeyOf('POST', '/v1/payment_intents'));
    }

    public function test_tracked_inventory_cannot_be_oversold(): void
    {
        DB::table('products')->where('id', $this->productId)->update(['track_inventory' => 1, 'current_stock' => 0]);
        $this->stripeApi->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'));

        $this->placeOrder()->assertStatus(422)->assertJsonPath('message', 'Insufficient stock for Widget.');

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, (int) DB::table('products')->value('current_stock'));
        $this->assertNull($this->idempotencyKeyOf('POST', '/v1/payment_intents'), 'No charge may be attempted.');
    }

    public function test_untracked_inventory_keeps_the_previous_decrement(): void
    {
        DB::table('products')->where('id', $this->productId)->update(['track_inventory' => 0, 'current_stock' => 0]);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture'));

        $this->placeOrder()->assertOk()->assertJsonPath('status', true);
        $this->assertSame(-1, (int) DB::table('products')->value('current_stock'));
    }

    public function test_checkout_idempotency_key_is_scoped_to_store_and_shopper(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_once', 'requires_capture'));
        $this->placeOrder()->assertOk();
        $first = $this->idempotencyKeyOf('POST', '/v1/payment_intents');
        $this->assertStringStartsWith('payment_s' . self::STORE_ID . '_', (string) $first);
        $this->assertStringNotContainsString('checkout-attempt-1', (string) $first, 'The raw client key is not used as-is.');

        // Another shopper reuses the same client key. Even if Stripe replays
        // the first intent, that shopper must not receive the first order.
        $this->stripeApi->requests = [];
        $this->stripeApi->on('GET', '/v1/payment_intents/pi_once', $this->intent('pi_once', 'requires_capture'));
        $this->placeOrder(['email' => 'mallory@example.test'])
            ->assertStatus(409)
            ->assertJsonMissingPath('data');

        $this->assertNotSame($first, $this->idempotencyKeyOf('POST', '/v1/payment_intents'));
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_refunding_an_uncaptured_authorization_cancels_it(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_held', 'requires_capture'));
        $this->placeOrder()->assertOk();
        $this->assertSame('authorized', DB::table('payments')->value('payment_status'));

        $this->stripeApi->requests = [];
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_held', $this->intent('pi_held', 'requires_capture'))
            ->on('POST', '/v1/payment_intents/pi_held/cancel', $this->intent('pi_held', 'canceled'));

        $refund = app(OrderController::class)->refund((string) DB::table('orders')->value('order_number'));

        $this->assertSame(200, $refund->status(), $refund->getContent());
        $this->assertSame('cancelled', DB::table('payments')->value('payment_status'));
        $this->assertSame(
            'order_void_' . DB::table('orders')->value('id'),
            $this->idempotencyKeyOf('POST', '/v1/payment_intents/pi_held/cancel')
        );
        $this->assertNull($this->idempotencyKeyOf('POST', '/v1/refunds'), 'An uncaptured intent is not refunded.');
    }

    public function test_declined_card_leaves_no_order_customer_stock_change_or_number(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', ['error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'generic_decline',
                'message' => 'Your card was declined.',
            ]], 402);

        $response = $this->placeOrder()->assertStatus(402)->assertJsonPath('status', false)
            ->assertJsonPath('error', 'Your card was declined.')
            ->assertJsonPath('code', 'card_declined')
            ->assertJsonPath('declineCode', 'generic_decline');

        $this->assertArrayNotHasKey('file', $response->json());
        $this->assertArrayNotHasKey('line', $response->json());
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertSame(0, DB::table('billing_information')->count());
        $this->assertSame(10, (int) DB::table('products')->value('current_stock'));
        $this->assertSame('1001', json_decode(DB::table('store_settings')->value('miscellaneous'), true)['startingOrderNumber']);
        // The failure is still logged (after the rollback).
        $this->assertSame(1, DB::table('system_logs')->where('severity', 'error')->count());
    }

    public function test_three_d_secure_keeps_nothing_then_resubmission_confirms_the_same_intent(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_3ds', 'requires_action'));

        $this->placeOrder()->assertOk()
            ->assertJsonPath('status', 'requires_action')
            ->assertJsonPath('paymentIntentId', 'pi_3ds')
            ->assertJsonPath('paymentIntentClientSecret', 'pi_3ds_secret')
            ->assertJsonPath('orderNumber', null);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertSame(10, (int) DB::table('products')->value('current_stock'));

        // Stripe.js handled the action; the intent now needs server confirmation.
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_3ds', $this->intent('pi_3ds', 'requires_confirmation'))
            ->on('POST', '/v1/payment_intents/pi_3ds/confirm', $this->intent('pi_3ds', 'requires_capture'));

        $this->placeOrder(['paymentIntentId' => 'pi_3ds'])->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('paymentIntentId', 'pi_3ds')
            ->assertJsonPath('orderNumber', '1001');
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('customers')->count(), 'The PaymentIntent retry must keep the original checkout customer.');
        $this->assertSame('pi_3ds', DB::table('payments')->value('stripe_session_id'));
        $this->assertSame(9, (int) DB::table('products')->value('current_stock'));
    }

    public function test_resubmitted_intent_with_a_different_amount_is_rejected(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('GET', '/v1/payment_intents/pi_other', array_merge($this->intent('pi_other', 'requires_confirmation'), ['amount' => 999]));

        $this->placeOrder(['paymentIntentId' => 'pi_other'])->assertStatus(422)
            ->assertJsonPath('message', 'This payment does not match the current checkout. Start the payment again.');
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_retry_with_the_same_idempotency_key_returns_the_existing_order(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_once', 'requires_capture'));
        $this->placeOrder()->assertOk()->assertJsonPath('status', true);

        // Stripe replays the original response for the same key.
        $this->stripeApi
            ->on('POST', '/v1/payment_intents', $this->intent('pi_once', 'requires_capture'), 200, ['Idempotent-Replayed' => 'true'])
            ->on('GET', '/v1/payment_intents/pi_once', $this->intent('pi_once', 'requires_capture'));

        $this->placeOrder()->assertOk()
            ->assertJsonPath('message', 'Order already placed successfully.')
            ->assertJsonPath('orderNumber', '1001');
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(1, DB::table('customers')->count(), 'A PaymentIntent idempotent retry must not add a checkout customer.');
        $this->assertSame(9, (int) DB::table('products')->value('current_stock'));
    }

    public function test_payment_method_from_another_account_is_rejected_before_any_write(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        // Not registered on acct_gb: Stripe answers resource_missing.

        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertStatus(422)
            ->assertJsonPath('message', 'The selected payment method is not available on this currency’s connected Stripe account. Recreate it using Stripe.js initialized with this store’s connected account for the selected currency.');
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('customers')->count());
    }

    public function test_connected_account_that_cannot_charge_is_unavailable_and_never_falls_back_to_the_platform(): void
    {
        $this->enableDynamicMode();
        // Configured, but Stripe has not verified it can charge.
        $this->connect('GBP', 'acct_gb', status: null);
        $this->stripeApi->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'));

        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])
            ->assertStatus(422)->assertJsonPath('status', false);
        // A valid guest session, so the refusal is about the account, not validation.
        $this->createSession(['currency' => 'GBP', 'stripeCurrency' => 'GBP'])
            ->assertStatus(422)->assertJsonPath('status', false);

        // Nothing was created anywhere: no PaymentIntent, Checkout Session
        // or other write on the platform account or the connected account.
        foreach ($this->stripeApi->requests as $request) {
            $this->assertNotSame('POST', $request['method'], $request['path']);
        }
        $this->assertSame([0, 0, 0], [
            DB::table('orders')->count(), DB::table('payments')->count(), DB::table('stripe_checkout_sessions')->count(),
        ]);
    }

    /**
     * BigCommerce: a display-only currency is shown to the shopper, but the
     * order is transacted in the store default currency. The charge must use
     * the default currency's connected account; the order keeps the shopper's
     * currency as its display currency.
     */
    public function test_dynamic_checkout_charges_display_only_currency_in_the_default_currency(): void
    {
        $this->enableDynamicMode();
        $this->connect('USD', 'acct_us');
        $eurId = $this->currency('EUR', transactional: false);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_us', 'requires_capture', 'usd'));

        $this->placeOrder(['selectedCurrency' => ['id' => $eurId, 'exchangeRate' => 1]])
            ->assertOk()->assertJsonPath('status', true);

        foreach (array_keys($this->stripeApi->requests) as $i) {
            if ($this->isPlatformAccountRead($i, 'acct_us')) {
                continue;
            }
            $this->assertSame('acct_us', $this->stripeApi->stripeAccountHeaderFor($i));
        }
        $payment = DB::table('payments')->first();
        $this->assertSame('acct_us', $payment->stripe_account_id);
        $this->assertSame('USD', $payment->stripe_currency);

        $order = DB::table('orders')->first();
        $this->assertSame('USD', $order->currency_code);
        $this->assertSame('EUR', $order->display_currency_code);
    }

    public function test_failure_after_authorization_rolls_back_and_releases_the_hold(): void
    {
        // Order numbering fails after Stripe authorized the payment.
        DB::table('store_settings')->delete();
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_held', 'requires_capture'))
            ->on('GET', '/v1/payment_intents/pi_held', $this->intent('pi_held', 'requires_capture'))
            ->on('POST', '/v1/payment_intents/pi_held/cancel', $this->intent('pi_held', 'canceled'));

        $this->placeOrder()->assertStatus(500)
            ->assertJsonMissingPath('file')
            ->assertJsonMissingPath('line')
            ->assertJsonPath('error', 'An unexpected error occurred. Please try again or contact support.');

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(10, (int) DB::table('products')->value('current_stock'));
        $this->assertContains('/v1/payment_intents/pi_held/cancel', array_column($this->stripeApi->requests, 'path'));
    }

    // ================================================================
    // Dashboard manual orders
    // ================================================================

    public function test_existing_customer_order_authorizes_on_the_currency_account(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $customerId = $this->customerWithUser('existing@example.test');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_dash', 'requires_capture', 'gbp'))
            ->on('GET', '/v1/payment_intents/pi_dash', $this->intent('pi_dash', 'requires_capture', 'gbp'));

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['selectedCurrency' => ['id' => $this->gbpId]]));

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertTrue($response->getData(true)['status']);
        $this->assertNull(DB::table('orders')->value('session_id'), 'Dashboard orders must not inherit a guest session.');
        $payment = DB::table('payments')->first();
        $this->assertSame('acct_gb', $payment->stripe_account_id);
        $this->assertSame('authorized', $payment->payment_status);
        foreach (array_keys($this->stripeApi->requests) as $i) {
            $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($i));
        }

        // A direct dashboard PaymentIntent: store, currency and customer at
        // creation; the order number once the order is committed.
        [, $create] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame(['store_id' => (string) self::STORE_ID, 'currency' => 'GBP', 'customer_id' => (string) $customerId], $create['params']['metadata']);
        $order = DB::table('orders')->first();
        [, $tag] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_dash');
        $this->assertSame(['metadata' => ['order_number' => (string) $order->order_number, 'customer_id' => (string) $order->customer_id]], $tag['params']);
    }

    public function test_existing_customer_three_d_secure_round_trip_and_retry(): void
    {
        $customerId = $this->customerWithUser('existing@example.test');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_dash3ds', 'requires_action'));

        $first = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId))->getData(true);
        $this->assertSame('requires_action', $first['status']);
        $this->assertSame('pi_dash3ds', $first['payment_intent_id']);
        $this->assertSame('pm_card', $first['payment_method_id']);
        $this->assertSame(0, DB::table('orders')->count());

        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_dash3ds', $this->intent('pi_dash3ds', 'requires_confirmation'))
            ->on('POST', '/v1/payment_intents/pi_dash3ds/confirm', $this->intent('pi_dash3ds', 'requires_capture'));

        $resubmit = $this->existingCustomerPayload($customerId, ['paymentIntentId' => 'pi_dash3ds']);
        $second = $this->dashboard('storeFromDashboard', $resubmit);
        $this->assertSame(200, $second->status(), $second->getContent());
        $this->assertTrue($second->getData(true)['status']);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame('authorized', DB::table('payments')->value('payment_status'));

        // Sending the same resubmission again must not create another order.
        $this->stripeApi->on('GET', '/v1/payment_intents/pi_dash3ds', $this->intent('pi_dash3ds', 'requires_capture'));
        $third = $this->dashboard('storeFromDashboard', $resubmit)->getData(true);
        $this->assertSame('Order already placed successfully.', $third['message']);
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_existing_customer_declined_card_keeps_nothing(): void
    {
        $customerId = $this->customerWithUser('existing@example.test');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', ['error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.',
            ]], 402);

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId));

        $this->assertSame(402, $response->status());
        $this->assertSame('Your card was declined.', $response->getData(true)['message']);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('billing_information')->count());
    }

    public function test_server_side_test_card_is_created_on_the_connected_account_in_dynamic_mode(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $customerId = $this->customerWithUser('existing@example.test');
        $this->stripeApi
            ->on('POST', '/v1/payment_methods', $this->paymentMethod('pm_server'))
            ->on('GET', '/v1/payment_methods/pm_server', $this->paymentMethod('pm_server'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_server', 'requires_capture', 'gbp', 'pm_server'))
            ->on('GET', '/v1/payment_intents/pi_server', $this->intent('pi_server', 'requires_capture', 'gbp', 'pm_server'));

        $payload = $this->existingCustomerPayload($customerId, ['selectedCurrency' => ['id' => $this->gbpId]]);
        $payload['paymentMethod'] = [
            'method' => 'credit_card', 'cardholderName' => 'Test Holder', 'creditCardNo' => '4242424242424242',
            'ccv2Value' => '123', 'expirationMonth' => '12', 'expirationYear' => (string) (date('Y') + 2),
        ];
        $response = $this->dashboard('storeFromDashboard', $payload);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame('POST', $this->stripeApi->requests[0]['method']);
        $this->assertSame('/v1/payment_methods', $this->stripeApi->requests[0]['path']);
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor(0));
    }

    public function test_new_customer_three_d_secure_creates_nothing_until_resubmitted(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_new3ds', 'requires_action'));

        $first = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload())->getData(true);
        $this->assertSame('requires_action', $first['status']);
        $this->assertSame('pi_new3ds', $first['payment_intent_id']);
        $this->assertSame([], $first['data']);
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertSame(0, DB::table('orders')->count());
        Mail::assertNothingSent();

        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_new3ds', $this->intent('pi_new3ds', 'requires_confirmation'))
            ->on('POST', '/v1/payment_intents/pi_new3ds/confirm', $this->intent('pi_new3ds', 'requires_capture'));

        $second = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload(['paymentIntentId' => 'pi_new3ds']));
        $this->assertSame(200, $second->status(), $second->getContent());
        $this->assertTrue($second->getData(true)['status']);
        $this->assertSame(1, DB::table('customers')->count());
        $this->assertSame('pi_new3ds', DB::table('payments')->value('stripe_session_id'));
    }

    public function test_new_customer_order_authorizes_on_the_platform_account_in_legacy_mode(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_newok', 'requires_capture'))
            ->on('GET', '/v1/payment_intents/pi_newok', $this->intent('pi_newok', 'requires_capture'));

        $response = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload());

        $this->assertSame(200, $response->status(), $response->getContent());
        $payment = DB::table('payments')->first();
        $this->assertNull(DB::table('orders')->value('session_id'), 'New-customer dashboard orders must not inherit a guest session.');
        $this->assertNull($payment->stripe_account_id);
        $this->assertSame('authorized', $payment->payment_status);
        $this->assertNull($this->stripeApi->stripeAccountHeaderFor(1));
    }

    // ================================================================
    // Storefront place-order: offline payment methods
    // ================================================================

    /** paymentMethodId as the storefront sends it for offline methods. */
    public static function absentPaymentMethodIds(): array
    {
        return [
            'omitted' => [false, null],
            'null' => [true, null],
            'empty string' => [true, ''],
        ];
    }

    /** @dataProvider absentPaymentMethodIds */
    public function test_cash_on_delivery_order_succeeds_without_a_payment_method_id(bool $send, ?string $paymentMethodId): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $payload = $this->offlinePayload('cash_on_delivery', 'Cash on delivery');
        if ($send) {
            $payload['paymentMethodId'] = $paymentMethodId;
        }
        $response = $this->postJson('/api/web/orders/place-order', $payload, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('orderNumber', '1001')
            ->assertJsonPath('paymentIntentId', null)
            ->assertJsonPath('paymentStatus', null)
            ->assertJsonPath('captureMethod', null);
        $this->assertOfflineOrderRecorded('Cash on delivery');
    }

    public function test_bank_deposit_succeeds_without_a_payment_method_id_even_when_stripe_is_not_set_up(): void
    {
        // Connect mode with no Stripe method or connection at all: a card
        // order would be refused, an offline order must not care.
        config([
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => true,
        ]);
        $this->offlineMethod('bank_deposit', 'Bank deposit', ['account_information' => 'IBAN XX00 TEST']);

        $this->placeOrder($this->offlinePayload('bank_deposit', 'Bank deposit', ['paymentMethodId' => '']))
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('orderNumber', '1001');
        $this->assertOfflineOrderRecorded('Bank deposit');
    }

    public static function otherOfflinePaymentMethods(): array
    {
        return [
            'check' => ['check', 'Check', ['payment_information' => 'Mail the check.']],
            'money order' => ['money_order', 'Money order', ['payment_information' => 'Mail the money order.']],
            'pay in store' => ['pay_in_store', 'Pay in-store', ['payment_information' => 'Visit our store.']],
        ];
    }

    /** @dataProvider otherOfflinePaymentMethods */
    public function test_check_money_order_and_pay_in_store_persist_billing_address(string $code, string $label, array $configuration): void
    {
        $this->offlineMethod($code, $label, $configuration);

        $this->placeOrder($this->offlinePayload($code, $label))
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertOfflineOrderRecorded($label);
    }

    public function test_offline_order_never_calls_stripe_even_with_a_payment_method_id(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery', ['paymentMethodId' => 'pm_card']))
            ->assertOk()
            ->assertJsonPath('status', true);
        $this->assertOfflineOrderRecorded('Cash on delivery');
    }

    public function test_offline_method_the_store_does_not_offer_is_rejected_before_any_write(): void
    {
        // Disabled for the store.
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.'], enabled: false);
        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'The selected payment method is not available for this store or currency.');

        // Store-wide only: an additional transactional currency (GBP) offers
        // only methods configured for it, as the storefront list does.
        DB::table('store_payment_methods')->update(['is_enabled' => true]);
        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1],
        ]))->assertStatus(422)->assertJsonPath('status', false);

        // Never set up at all.
        $this->placeOrder($this->offlinePayload('bank_deposit', 'Bank deposit'))->assertStatus(422);

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertSame(10, (int) DB::table('products')->value('current_stock'));
        $this->assertSame([], $this->stripeApi->requests);
    }

    /** Payloads that are not offline keep requiring paymentMethodId. */
    public static function gatewayPaymentsWithoutAnId(): array
    {
        return [
            'no code (existing payload)' => [['paymentMethod' => 'card']],
            'stripe' => [['paymentMethod' => 'Stripe', 'paymentMethodCode' => 'stripe']],
            'paypal' => [['paymentMethod' => 'PayPal', 'paymentMethodCode' => 'paypal']],
            'apple pay' => [['paymentMethod' => 'Apple Pay', 'paymentMethodCode' => 'apple_pay']],
            'google pay' => [['paymentMethod' => 'Google Pay', 'paymentMethodCode' => 'google_pay']],
            'unknown code' => [['paymentMethod' => 'Something', 'paymentMethodCode' => 'not_a_method']],
            // Offline is decided by the code, never by the display label.
            'offline label without code' => [['paymentMethod' => 'Cash on delivery']],
            'offline label, stripe code' => [['paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'stripe']],
        ];
    }

    /** @dataProvider gatewayPaymentsWithoutAnId */
    public function test_gateway_payments_without_a_payment_method_id_fail_validation(array $method): void
    {
        config(['app.debug' => true]); // expose the validation message
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $payload = array_replace($this->offlinePayload('cash_on_delivery', 'Cash on delivery'), $method);
        if (!array_key_exists('paymentMethodCode', $method)) {
            unset($payload['paymentMethodCode']);
        }
        $payload['paymentMethodId'] = '';

        // Validation errors are 422 with field errors (they were a 500
        // "Order creation failed" before).
        $response = $this->placeOrder($payload);
        $response->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonValidationErrors(['paymentMethodId']);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame([], $this->stripeApi->requests);
    }

    public function test_stripe_with_a_valid_payment_method_id_and_code_still_charges_through_stripe(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture'));

        $this->placeOrder(['paymentMethod' => 'Stripe', 'paymentMethodCode' => 'stripe'])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('paymentIntentId', 'pi_ok')
            ->assertJsonPath('paymentStatus', 'requires_capture')
            ->assertJsonPath('captureMethod', 'manual');

        $this->assertSame('pi_ok', DB::table('payments')->value('stripe_session_id'));
        $this->assertSame('authorized', DB::table('payments')->value('payment_status'));
        $this->assertSame(
            '1 Test Street',
            json_decode((string) DB::table('orders')->value('billing_address'), true)['addressLine1']
        );
        $orderNumber = DB::table('orders')->value('order_number');
        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ])->assertOk()->assertJsonPath('data.billingAddress.addressLine1', '1 Test Street');
        $intentRequest = collect($this->stripeApi->requests)->firstWhere('path', '/v1/payment_intents');
        $this->assertNotNull($intentRequest, 'The PaymentIntent must still be created.');
    }

    public function test_non_empty_stripe_billing_details_override_the_checkout_snapshot(): void
    {
        $paymentMethod = $this->paymentMethod('pm_card');
        $paymentMethod['billing_details']['email'] = 'stripe@example.test';
        $paymentMethod['billing_details']['address'] = [
            'line1' => 'Stripe Billing Street',
            'line2' => null,
            'city' => 'San Francisco',
            'state' => 'CA',
            'postal_code' => '94105',
            'country' => 'US',
        ];
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $paymentMethod)
            ->on('POST', '/v1/payment_intents', $this->intent('pi_billing', 'requires_capture'));

        $this->placeOrder()->assertOk();
        $saved = json_decode((string) DB::table('orders')->value('billing_address'), true);
        $this->assertSame('stripe@example.test', $saved['email']);
        $this->assertSame('Stripe Billing Street', $saved['addressLine1']);
        $this->assertSame('San Francisco', $saved['city']);
        $this->assertSame('US', $saved['country']);
    }

    // ================================================================
    // Helpers
    // ================================================================

    public function test_customer_is_created_for_each_attempt_and_settings_reach_the_payment_intent(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', [
            'transaction_type' => 'authorize_capture',
            'create_customer_on_payment_attempt' => true,
            'send_receipt_email' => true,
            'statement_descriptor' => 'ACME STORE',
        ]);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/customers', ['id' => 'cus_attempt', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'succeeded', 'gbp'));

        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])
            ->assertOk()->assertJsonPath('status', true);

        [$customerIndex, $customer] = $this->stripeRequestTo('POST', '/v1/customers');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($customerIndex));
        // Creation sends only stable metadata; contact details are a separate update.
        $this->assertSame('payment_attempt', $customer['params']['metadata']['purpose']);
        $this->assertArrayNotHasKey('email', $customer['params']);
        [$updateIndex, $update] = $this->stripeRequestTo('POST', '/v1/customers/cus_attempt');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($updateIndex));
        $this->assertSame('ada@example.test', $update['params']['email']);
        [$intentIndex, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($intentIndex));
        $this->assertSame('cus_attempt', $intent['params']['customer']);
        $this->assertSame('automatic', $intent['params']['capture_method']);
        // The receipt goes out once the order exists, never at creation.
        $this->assertArrayNotHasKey('receipt_email', $intent['params']);
        $this->assertSame('ACME STORE', $intent['params']['statement_descriptor_suffix']);
        $this->assertSame(['card'], $intent['params']['payment_method_types']);
        $this->assertArrayNotHasKey('setup_future_usage', $intent['params']);
        $this->assertSame('completed', DB::table('payments')->value('payment_status'));
        // Only manual_payment creates an order awaiting fulfillment; Stripe orders start awaiting payment.
        $this->assertSame('Awaiting Payment', DB::table('orders')->value('status'));
        // A per-attempt customer is not a saved-cards customer.
        $this->assertSame(0, DB::table('stripe_customers')->count());

        // Once the order exists: its description on the PaymentIntent and,
        // as the payment is already captured, the receipt email on its
        // charge (Stripe sends a live-mode receipt when receipt_email is set).
        [$describeIndex, $describe] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($describeIndex));
        $this->assertSame([
            'description' => 'Order # 1001 for ada@example.test',
            'metadata' => ['order_number' => '1001', 'customer_id' => (string) DB::table('orders')->value('customer_id')],
        ], $describe['params']);
        [$chargeIndex, $charge] = $this->stripeRequestTo('POST', '/v1/charges/ch_pi_gb');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($chargeIndex));
        $this->assertSame(['receipt_email' => 'ada@example.test', 'description' => 'Order # 1001 for ada@example.test'], $charge['params']);
    }

    /**
     * Checkout Session receipts follow the store's setting and are set once
     * the order exists: on the charge when the payment is already captured,
     * on the PaymentIntent when it is only authorized (Stripe sends the
     * receipt at capture). Never at session creation.
     */
    public function test_captured_checkout_session_receipt_is_set_on_its_charge_after_the_order(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture', 'send_receipt_email' => true]);
        $this->createSession()->assertOk();
        [, $create] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertArrayNotHasKey('receipt_email', $create['params']['payment_intent_data'] ?? []);

        $this->paidSessionRoutes([], 'succeeded');
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])->assertOk();

        [, $update] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb');
        $this->assertSame(['description' => 'Order # 1001 for ada@example.test'], $update['params']);
        [$chargeIndex, $charge] = $this->stripeRequestTo('POST', '/v1/charges/ch_pi_gb');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($chargeIndex));
        $this->assertSame(['receipt_email' => 'ada@example.test', 'description' => 'Order # 1001 for ada@example.test'], $charge['params']);
    }

    public function test_authorized_checkout_session_receipt_is_set_on_its_payment_intent_after_the_order(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize', 'send_receipt_email' => true]);
        $this->createSession()->assertOk();
        [, $create] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertArrayNotHasKey('receipt_email', $create['params']['payment_intent_data'] ?? []);

        $this->paidSessionRoutes([], 'requires_capture');
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])->assertOk();

        [, $update] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb');
        $this->assertSame(['description' => 'Order # 1001 for ada@example.test', 'receipt_email' => 'ada@example.test'], $update['params']);
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/charges/ch_pi_gb'));
    }

    public function test_authorize_only_and_no_customer_by_default(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertOk();

        [, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('manual', $intent['params']['capture_method']);
        foreach (['customer', 'receipt_email', 'statement_descriptor_suffix', 'setup_future_usage', 'payment_method_configuration'] as $absent) {
            $this->assertArrayNotHasKey($absent, $intent['params']);
        }
        $this->assertNull($this->stripeRequestTo('POST', '/v1/customers', required: false));
        $this->assertSame('authorized', DB::table('payments')->value('payment_status'));
    }

    public function test_a_saved_card_belongs_to_its_shopper_and_account_only(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', ['saved_cards_enabled' => true]);
        $gbp = ['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]];

        // Guests cannot save cards.
        $this->stripeApi->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'));
        $this->placeOrder($gbp + ['savePaymentMethod' => true])->assertStatus(422)->assertJsonPath('status', false);
        $this->assertSame(0, DB::table('orders')->count());

        // A signed-in shopper saves the card on their own customer.
        $this->customerWithUser('grace@example.test');
        $graceId = (int) DB::table('users')->where('email', 'grace@example.test')->value('id');
        $this->stripeApi
            ->on('POST', '/v1/customers', ['id' => 'cus_grace', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));
        $this->placeOrder($gbp + ['savePaymentMethod' => true, 'email' => 'grace@example.test'])->assertOk()->assertJsonPath('status', true);

        [$intentIndex, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($intentIndex));
        $this->assertSame('cus_grace', $intent['params']['customer']);
        $this->assertSame('on_session', $intent['params']['setup_future_usage']);
        $saved = DB::table('stripe_customers')->get();
        $this->assertCount(1, $saved);
        $this->assertSame([$graceId, 'acct_gb', 0, 'cus_grace'], [(int) $saved[0]->user_id, $saved[0]->account_key, (int) $saved[0]->livemode, $saved[0]->stripe_customer_id]);

        // Another shopper cannot pay with Grace's saved card.
        $this->customerWithUser('alan@example.test');
        $this->stripeApi->on('GET', '/v1/payment_methods/pm_saved', $this->paymentMethod('pm_saved') + ['customer' => 'cus_grace']);
        $creationsBefore = count(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST'));
        $this->placeOrder($gbp + ['paymentMethodId' => 'pm_saved', 'email' => 'alan@example.test'])
            ->assertStatus(422)->assertJsonPath('message', 'This saved card cannot be used for this checkout.');
        $this->assertCount($creationsBefore, array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST'), 'Nothing may be created in Stripe.');
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_payment_method_configuration_replaces_the_method_type_list(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', ['payment_method_configuration_id' => 'pmc_gb']);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertOk();

        [, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('pmc_gb', $intent['params']['payment_method_configuration']);
        $this->assertArrayNotHasKey('payment_method_types', $intent['params']);
        $this->assertSame('never', $intent['params']['automatic_payment_methods']['allow_redirects']);
        $this->assertTrue(in_array($intent['params']['automatic_payment_methods']['enabled'], [true, 'true'], true));
    }

    public function test_a_card_saved_through_3d_secure_is_kept_listed_and_reused_on_the_next_purchase(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', ['saved_cards_enabled' => true]);
        $gbp = ['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1], 'email' => 'grace@example.test'];
        $this->customerWithUser('grace@example.test');
        $graceId = (int) DB::table('users')->where('email', 'grace@example.test')->value('id');
        $withCustomer = fn (array $intent) => $intent + ['customer' => 'cus_grace'];

        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/customers', ['id' => 'cus_grace', 'object' => 'customer'])
            ->on('POST', '/v1/customers/cus_grace', ['id' => 'cus_grace', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $withCustomer($this->intent('pi_3ds', 'requires_action', 'gbp')));

        // 3D Secure: the order is not kept, the shopper's customer link is.
        $this->placeOrder($gbp + ['savePaymentMethod' => true])->assertOk()->assertJsonPath('status', 'requires_action');
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(
            [[$graceId, 'acct_gb', 0, 'cus_grace']],
            DB::table('stripe_customers')->get()->map(fn ($row) => [(int) $row->user_id, $row->account_key, (int) $row->livemode, $row->stripe_customer_id])->all()
        );
        [, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame(['cus_grace', 'on_session'], [$intent['params']['customer'], $intent['params']['setup_future_usage']]);

        // Resubmission after the challenge completes the same intent.
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_3ds', $withCustomer($this->intent('pi_3ds', 'requires_confirmation', 'gbp')))
            ->on('POST', '/v1/payment_intents/pi_3ds/confirm', $withCustomer($this->intent('pi_3ds', 'requires_capture', 'gbp')));
        $this->placeOrder($gbp + ['savePaymentMethod' => true, 'paymentIntentId' => 'pi_3ds'])
            ->assertOk()->assertJsonPath('status', true);
        $this->assertSame('authorized', DB::table('payments')->value('payment_status'));
        $this->assertSame(1, DB::table('stripe_customers')->count());
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/customers'));

        // Stripe attached the card to the customer: the shopper sees it.
        $this->stripeApi->on('GET', '/v1/customers/cus_grace/payment_methods', ['object' => 'list', 'has_more' => false, 'data' => [
            ['id' => 'pm_card', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_grace',
                'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]],
        ]]);
        $this->getJson('/api/web/stripe/saved-payment-methods?currency=GBP', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->assertJsonPath('data.paymentMethods.0.id', 'pm_card')->assertJsonPath('data.paymentMethods.0.last4', '4242');

        // Next purchase with the saved card: same customer, nothing new saved or created.
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card') + ['customer' => 'cus_grace'])
            ->on('POST', '/v1/payment_intents', $withCustomer($this->intent('pi_ok', 'requires_capture', 'gbp')));
        $this->placeOrder($gbp, 'checkout-attempt-2')->assertOk()->assertJsonPath('status', true);
        [, $second] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_grace', $second['params']['customer']);
        $this->assertArrayNotHasKey('setup_future_usage', $second['params']);
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/customers'));
        $this->assertSame(2, DB::table('orders')->count());
    }

    public function test_saved_cards_customers_are_separate_per_connected_account_and_mode(): void
    {
        config([
            'services.stripe.connect.live.secret' => 'sk_live_connect_platform',
            'services.stripe.connect.live.key' => 'pk_live_connect_platform',
        ]);
        $this->enableDynamicMode();
        $eurId = $this->currency('EUR');
        $this->connect('GBP', 'acct_gb');
        $this->connect('EUR', 'acct_eu');
        \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('EUR')->firstOrFail()->update([
            'livemode' => true, 'credentials' => ['stripe_user_id' => 'acct_eu', 'access_token' => 'tok_live', 'livemode' => true],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->where('stripe_account_id', 'acct_eu')->update(['livemode' => true]);
        $this->stripeSettingsFor('GBP', ['saved_cards_enabled' => true]);
        $this->stripeSettingsFor('EUR', ['saved_cards_enabled' => true]);
        $this->customerWithUser('grace@example.test');

        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/customers', ['id' => 'cus_gb', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));
        // The shopper saves a card in each currency (a saved-cards Customer is
        // created only when a card is saved, or with per-attempt Customers on).
        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1], 'email' => 'grace@example.test', 'savePaymentMethod' => true])->assertOk();

        $this->stripeApi
            ->on('POST', '/v1/customers', ['id' => 'cus_eu', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', array_replace($this->intent('pi_ok', 'requires_capture', 'eur'), ['livemode' => true]));
        $this->placeOrder(['selectedCurrency' => ['id' => $eurId, 'exchangeRate' => 1], 'email' => 'grace@example.test', 'savePaymentMethod' => true], 'checkout-attempt-2')->assertOk();

        $links = DB::table('stripe_customers')->orderBy('id')->get()
            ->map(fn ($row) => [$row->account_key, (int) $row->livemode, $row->stripe_customer_id])->all();
        $this->assertSame([['acct_gb', 0, 'cus_gb'], ['acct_eu', 1, 'cus_eu']], $links);

        [$liveIndex, $liveIntent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_eu', $liveIntent['params']['customer']);
        $this->assertSame('acct_eu', $this->stripeApi->stripeAccountHeaderFor($liveIndex));
        $this->assertSame('Bearer sk_live_connect_platform', $this->stripeApi->authorizationFor($liveIndex));

        // Platform contexts never share customers with each other.
        $this->assertSame('platform:sandbox_fallback', \App\Services\StripeCheckoutCustomers::accountKey([]));
        config(['services.stripe.connect.connect_enabled' => false]);
        $this->assertSame('platform:legacy', \App\Services\StripeCheckoutCustomers::accountKey([]));
    }

    public function test_signed_in_shopper_always_pays_with_their_own_customer_when_per_attempt_customers_are_on(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', ['saved_cards_enabled' => true, 'create_customer_on_payment_attempt' => true]);
        $gbp = ['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]];
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/customers', ['id' => 'cus_attempt', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        // Guest: a per-attempt customer.
        $this->placeOrder($gbp)->assertOk();
        [, $guestCustomer] = $this->stripeRequestTo('POST', '/v1/customers');
        $this->assertSame('payment_attempt', $guestCustomer['params']['metadata']['purpose']);
        [, $guestIntent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_attempt', $guestIntent['params']['customer']);
        $this->assertSame(0, DB::table('stripe_customers')->count());

        // Signed-in shopper, new card, not saved: their persistent customer, twice.
        $this->customerWithUser('grace@example.test');
        $this->stripeApi
            ->on('POST', '/v1/customers', ['id' => 'cus_grace', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture', 'gbp'));
        $this->placeOrder($gbp + ['email' => 'grace@example.test'], 'checkout-attempt-2')->assertOk();
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_held', 'requires_capture', 'gbp'));
        $this->placeOrder($gbp + ['email' => 'grace@example.test'], 'checkout-attempt-3')->assertOk();

        $customerCreations = array_values(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/customers'));
        $this->assertCount(2, $customerCreations, 'One per-attempt customer for the guest, one persistent customer for the shopper.');
        $this->assertSame('saved_cards', $customerCreations[1]['params']['metadata']['purpose']);
        $intents = array_values(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/payment_intents'));
        $this->assertSame(['cus_attempt', 'cus_grace', 'cus_grace'], array_map(fn ($r) => $r['params']['customer'], $intents));
        $this->assertArrayNotHasKey('setup_future_usage', $intents[2]['params']);
        $this->assertSame(1, DB::table('stripe_customers')->count());
    }

    public function test_customer_creation_retried_with_changed_details_sends_identical_creation_parameters(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', ['create_customer_on_payment_attempt' => true]);
        $gbp = ['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]];
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/customers', ['id' => 'cus_attempt', 'object' => 'customer'])
            ->on('POST', '/v1/customers/cus_attempt', ['id' => 'cus_attempt', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', ['error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.',
            ]], 402);

        // Declined, then retried (same Idempotency-Key, same shopper email) with a corrected name.
        $this->placeOrder($gbp + ['firstName' => 'Ada'])->assertStatus(402);
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));
        $this->placeOrder($gbp + ['firstName' => 'Augusta'])->assertOk()->assertJsonPath('status', true);

        $creations = array_values(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/customers'));
        $this->assertCount(2, $creations);
        // Same key, same parameters: Stripe replays the first customer.
        $this->assertSame($creations[0]['params'], $creations[1]['params']);
        $this->assertArrayNotHasKey('email', $creations[0]['params']);
        $this->assertArrayNotHasKey('name', $creations[0]['params']);
        $this->assertSame($this->headerOf($creations[0], 'Idempotency-Key'), $this->headerOf($creations[1], 'Idempotency-Key'));
        // Details are set separately, with the latest values.
        [, $update] = $this->stripeRequestTo('POST', '/v1/customers/cus_attempt');
        $this->assertSame(['email' => 'ada@example.test', 'name' => 'Augusta Lovelace'], $update['params']);
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_saved_cards_and_intents_are_usable_only_by_their_own_shopper_and_store(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', ['saved_cards_enabled' => true]);
        $gbp = ['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]];
        $this->customerWithUser('grace@example.test');
        $graceId = (int) DB::table('users')->where('email', 'grace@example.test')->value('id');
        DB::table('stripe_customers')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $graceId, 'account_key' => 'acct_gb', 'livemode' => false,
            'stripe_customer_id' => 'cus_grace', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // A second link to the same Stripe customer is refused by the database.
        $this->customerWithUser('alan@example.test');
        $alanId = (int) DB::table('users')->where('email', 'alan@example.test')->value('id');
        try {
            DB::table('stripe_customers')->insert([
                'store_id' => self::STORE_ID, 'user_id' => $alanId, 'account_key' => 'acct_gb', 'livemode' => false,
                'stripe_customer_id' => 'cus_grace', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->fail('One Stripe customer was linked to two shoppers.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('stripe_customers_account_customer_unique', $e->getMessage());
        }

        // Alan cannot pay with Grace's saved card, nor resume Grace's intent.
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_saved', $this->paymentMethod('pm_saved') + ['customer' => 'cus_grace'])
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('GET', '/v1/payment_intents/pi_3ds', $this->intent('pi_3ds', 'requires_confirmation', 'gbp') + ['customer' => 'cus_grace'])
            ->on('GET', '/v1/customers/cus_grace', ['id' => 'cus_grace', 'object' => 'customer',
                'metadata' => ['purpose' => 'saved_cards', 'store_id' => (string) self::STORE_ID, 'user_id' => (string) $graceId]]);
        $this->placeOrder($gbp + ['paymentMethodId' => 'pm_saved', 'email' => 'alan@example.test'])
            ->assertStatus(422)->assertJsonPath('message', 'This saved card cannot be used for this checkout.');
        $this->placeOrder($gbp + ['paymentIntentId' => 'pi_3ds', 'email' => 'alan@example.test'])
            ->assertStatus(422)->assertJsonPath('message', 'This payment does not match the current checkout. Start the payment again.');
        // A guest cannot resume it either.
        auth('sanctum')->forgetUser();
        $this->app['auth']->forgetGuards();
        $this->placeOrder($gbp + ['paymentIntentId' => 'pi_3ds', 'email' => 'grace@example.test'])->assertStatus(422);
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_3ds/confirm'));
        $this->assertSame(0, DB::table('orders')->count());

        // A customer account of another store is a guest here.
        $otherStoreUserId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID + 1, 'name' => 'Other', 'email' => 'other@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::findOrFail($otherStoreUserId), 'sanctum');
        $this->placeOrder($gbp + ['savePaymentMethod' => true, 'email' => 'other@example.test'])->assertStatus(422);
        $this->getJson('/api/web/stripe/saved-payment-methods?currency=GBP', ['X-Store-Hash' => self::STORE_HASH])->assertForbidden();

        // A link lost before it was recorded is restored for its own shopper
        // only after Stripe confirms the customer is theirs.
        DB::table('stripe_customers')->delete();
        $this->actingAs(User::findOrFail($graceId), 'sanctum');
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture', 'gbp') + ['customer' => 'cus_grace']);
        $this->placeOrder($gbp + ['paymentMethodId' => 'pm_saved', 'email' => 'grace@example.test'])->assertOk()->assertJsonPath('status', true);
        $this->assertSame('cus_grace', DB::table('stripe_customers')->where('user_id', $graceId)->value('stripe_customer_id'));
        [, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_grace', $intent['params']['customer']);
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/customers'));
    }

    public function test_guest_order_session_header_is_normalized_and_controls_order_detail_access(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'), headers: [
            'X-Session-ID' => '  "guest-session-normalized"  ',
        ])->assertOk();

        $orderNumber = DB::table('orders')->value('order_number');
        $this->assertSame('guest-session-normalized', DB::table('orders')->value('session_id'));
        $savedBilling = json_decode((string) DB::table('orders')->value('billing_address'), true);
        $this->assertSame('1 Test Street', $savedBilling['addressLine1']);
        $this->assertSame('ada@example.test', $savedBilling['email']);
        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-normalized',
        ])->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.billingAddress.addressLine1', '1 Test Street')
            ->assertJsonPath('data.billingAddress.country', 'GB');
        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'another-guest-session',
        ])->assertNotFound();
    }

    public function test_legacy_order_without_an_associated_billing_record_returns_null_address(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))->assertOk();

        $order = DB::table('orders')->first();
        DB::table('orders')->where('id', $order->id)->update([
            'billing_information_id' => null,
            'billing_address' => null,
        ]);
        DB::table('billing_information')->where('id', $order->billing_information_id)->delete();

        $this->getJson('/api/web/orders/order-detail?orderId=' . $order->order_number, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ])->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.billingAddress', null);
    }

    public function test_legacy_order_uses_its_linked_billing_record_when_snapshot_is_missing(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))->assertOk();

        $order = DB::table('orders')->first();
        DB::table('orders')->where('id', $order->id)->update(['billing_address' => null]);

        $this->getJson('/api/web/orders/order-detail?orderId=' . $order->order_number, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ])->assertOk()
            ->assertJsonPath('data.billingAddress.name', 'Ada Lovelace')
            ->assertJsonPath('data.billingAddress.email', 'ada@example.test')
            ->assertJsonPath('data.billingAddress.addressLine1', '1 Test Street');
    }

    public function test_guest_card_order_is_readable_right_after_place_order_with_the_same_session(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture'));

        $orderNumber = $this->placeOrder()->assertOk()->json('orderNumber');

        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ])->assertOk()->assertJsonPath('data.orderNumber', (string) $orderNumber);
    }

    public function test_guest_order_with_a_registered_email_is_readable_by_the_guest_session(): void
    {
        // The email belongs to an account, but the shopper is not signed in.
        $this->customerWithUser('ada@example.test');
        $this->app['auth']->forgetGuards();
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $orderNumber = $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))->assertOk()->json('orderNumber');
        $this->assertSame('guest-session-from-test', DB::table('orders')->value('session_id'));

        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ])->assertOk();
    }

    public function test_guest_order_detail_with_a_placeholder_bearer_token_is_still_a_guest_request(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $orderNumber = $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))->assertOk()->json('orderNumber');

        foreach (['Bearer null', 'Bearer undefined', 'Bearer '] as $authorization) {
            $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
                'X-Store-Hash' => self::STORE_HASH,
                'X-Session-ID' => 'guest-session-from-test',
                'Authorization' => $authorization,
            ])->assertOk();
        }
    }

    public function test_guest_session_of_another_store_cannot_read_the_order(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'), headers: [
            'X-Session-ID' => 'shared-guest-session',
        ])->assertOk();
        $orderNumber = DB::table('orders')->value('order_number');
        $this->assertSame('shared-guest-session', DB::table('orders')->value('session_id'));
        $this->assertNull(DB::table('orders')->value('user_id'));

        // A second store, resolved by its own hash. The mocked resolver keeps
        // the test database connected, so only the store scoping separates
        // the two (production tenants also have separate databases).
        DB::connection('central')->table('stores')->insert([
            'id' => 2, 'store_hash' => 'store-otherstore01', 'legacy_store_id' => self::STORE_ID + 100,
            'name' => 'Other store', 'provisioning_status' => 'active',
            // Unique per store; the mocked resolver keeps the test connection.
            'tenant_database' => DB::connection('tenant')->getDatabaseName() . '_other',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturnUsing(
            fn ($hash) => DB::connection('central')->table('stores')->where('store_hash', $hash)->first()
        );
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => 'store-otherstore01',
            'X-Session-ID' => 'shared-guest-session',
        ])->assertNotFound();
        // The owning store still finds it with the same session.
        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'shared-guest-session',
        ])->assertOk()->assertJsonPath('status', true);
    }

    public function test_guest_order_requires_a_valid_session_header_before_writing_or_charging(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'), headers: [
            'X-Session-ID' => '   "  ',
        ])->assertStatus(422)->assertJsonValidationErrors('sessionId');

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame([], $this->stripeApi->requests);
    }

    public function test_authenticated_order_does_not_store_the_guest_session_header(): void
    {
        $this->customerWithUser('ada@example.test');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture'));

        $this->placeOrder()->assertOk();

        $order = DB::table('orders')->first();
        $this->assertSame((int) DB::table('users')->where('email', 'ada@example.test')->value('id'), (int) $order->user_id);
        $this->assertNull($order->session_id);
    }

    // ================================================================
    // Guest cart and checkout form cleanup after the order is placed
    // ================================================================

    public function test_offline_guest_order_clears_only_its_own_sessions_cart_shipping_and_checkout_form(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        // The cart and checkout-form APIs store the header as the storefront sends it: quoted.
        $mine = $this->guestCheckoutData('"guest-session-from-test"');
        $otherSession = $this->guestCheckoutData('another-guest-session');
        $otherStore = $this->guestCheckoutData('"guest-session-from-test"', self::STORE_ID + 100);

        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'), headers: [
            'X-Session-ID' => '"guest-session-from-test"',
        ])->assertOk()->assertJsonPath('status', true);

        $this->assertSame('guest-session-from-test', DB::table('orders')->value('session_id'));
        $this->assertGuestCheckoutCleared($mine);
        $this->assertGuestCheckoutKept($otherSession);
        $this->assertGuestCheckoutKept($otherStore);
    }

    public function test_bank_deposit_guest_order_clears_the_unquoted_session_too(): void
    {
        $this->offlineMethod('bank_deposit', 'Bank deposit', ['account_information' => 'IBAN XX00 TEST']);
        $mine = $this->guestCheckoutData('guest-session-from-test');
        $other = $this->guestCheckoutData('guest-session-from-test-2');

        $this->placeOrder($this->offlinePayload('bank_deposit', 'Bank deposit'))->assertOk();

        $this->assertGuestCheckoutCleared($mine);
        $this->assertGuestCheckoutKept($other);
    }

    public function test_successful_card_payment_clears_the_guest_checkout(): void
    {
        $mine = $this->guestCheckoutData('"guest-session-from-test"');
        $other = $this->guestCheckoutData('another-guest-session');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture'));

        $this->placeOrder(headers: ['X-Session-ID' => '"guest-session-from-test"'])->assertOk()->assertJsonPath('status', true);

        $this->assertGuestCheckoutCleared($mine);
        $this->assertGuestCheckoutKept($other);
    }

    public function test_failed_validation_declined_card_three_d_secure_and_rollback_keep_the_guest_checkout(): void
    {
        $mine = $this->guestCheckoutData('"guest-session-from-test"');
        $headers = ['X-Session-ID' => '"guest-session-from-test"'];

        // Validation fails.
        // (place-order reports this one as a 500 "Order creation failed"; unchanged here.)
        $this->placeOrder(['email' => 'not-an-email'], headers: $headers)->assertJsonPath('status', false);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertGuestCheckoutKept($mine);

        // Offline method the store does not offer.
        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'), headers: $headers)->assertStatus(422);
        $this->assertGuestCheckoutKept($mine);

        // Declined card.
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', ['error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.',
            ]], 402);
        $this->placeOrder(headers: $headers)->assertStatus(402);
        $this->assertGuestCheckoutKept($mine);

        // 3D Secure still to complete: the payment is not done yet.
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_3ds', 'requires_action'));
        $this->placeOrder(idempotencyKey: 'checkout-attempt-2', headers: $headers)->assertOk()->assertJsonPath('status', 'requires_action');
        $this->assertGuestCheckoutKept($mine);

        // Order creation fails after authorization and rolls back.
        DB::table('store_settings')->delete();
        $this->stripeApi
            ->on('POST', '/v1/payment_intents', $this->intent('pi_held', 'requires_capture'))
            ->on('GET', '/v1/payment_intents/pi_held', $this->intent('pi_held', 'requires_capture'))
            ->on('POST', '/v1/payment_intents/pi_held/cancel', $this->intent('pi_held', 'canceled'));
        $this->placeOrder(idempotencyKey: 'checkout-attempt-3', headers: $headers)->assertStatus(500);

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertGuestCheckoutKept($mine);
    }

    public function test_checkout_session_guest_checkout_is_cleared_by_the_webhook_once_and_keeps_later_items(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $mine = $this->guestCheckoutData('"guest-session-from-test"', createdAt: now()->subMinutes(5));
        $other = $this->guestCheckoutData('another-guest-session');

        $this->postJson('/api/web/checkout/stripe-session', $this->sessionPayload(), [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => '"guest-session-from-test"',
        ])->assertOk();
        // Creating the session (nothing paid yet) clears nothing.
        $this->assertGuestCheckoutKept($mine);

        // Added to the cart after checkout began: not part of this order.
        $later = DB::table('carts')->insertGetId([
            'store_id' => self::STORE_ID, 'session_id' => '"guest-session-from-test"', 'product_id' => $this->productId,
            'quantity' => 2, 'isdraftcart' => 0, 'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute(),
        ]);

        $this->paidSessionRoutes();
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject())->assertOk();

        $this->assertSame(1, DB::table('orders')->count());
        $this->assertGuestCheckoutCleared($mine);
        $this->assertGuestCheckoutKept($other);
        $this->assertNull(DB::table('carts')->where('id', $later)->value('deleted_at'));

        // Redelivered webhook and the late browser call change nothing more.
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_cs_again')->assertOk();
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])->assertOk();
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertNull(DB::table('carts')->where('id', $later)->value('deleted_at'));
        $this->assertGuestCheckoutKept($other);
    }

    public function test_cleanup_is_idempotent_and_never_matches_another_session(): void
    {
        $mine = $this->guestCheckoutData('"guest-session-from-test"');
        $similar = $this->guestCheckoutData('guest-session-from-test-extra');
        $cleanup = app(\App\Services\GuestCheckoutCleanupService::class);

        $first = $cleanup->clearGuestSession(self::STORE_ID, 'guest-session-from-test', ['guest-session-from-test-extra']);
        $second = $cleanup->clearGuestSession(self::STORE_ID, 'guest-session-from-test');

        $this->assertSame(['carts' => 1, 'shippingRates' => 1, 'checkoutForms' => 1], $first);
        $this->assertSame(['carts' => 0, 'shippingRates' => 0, 'checkoutForms' => 0], $second);
        $this->assertGuestCheckoutCleared($mine);
        $this->assertGuestCheckoutKept($similar);
        $this->assertSame([], \App\Services\GuestCheckoutCleanupService::sessionValues('  "  '));
    }

    public function test_authenticated_checkout_cleanup_is_unchanged_and_leaves_guest_sessions_alone(): void
    {
        $this->customerWithUser('ada@example.test');
        $userId = (int) DB::table('users')->where('email', 'ada@example.test')->value('id');
        $userCart = DB::table('carts')->insertGetId([
            'store_id' => self::STORE_ID, 'user_id' => $userId, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('checkout_form_data')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $userId, 'billing_form_data' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $guest = $this->guestCheckoutData('guest-session-from-test');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture'));

        $this->placeOrder()->assertOk();

        $this->assertNotNull(DB::table('carts')->where('id', $userCart)->value('deleted_at'));
        $this->assertSame(0, DB::table('checkout_form_data')->where('user_id', $userId)->count());
        $this->assertGuestCheckoutKept($guest);
    }

    // ================================================================
    // order_calculations: one row per placed order, keyed by order number
    // ================================================================

    public function test_offline_order_records_its_calculation_by_order_number_and_store_id(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $orderNumber = $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))->assertOk()->json('orderNumber');

        $order = DB::table('orders')->first();
        $this->assertSame('1001', $orderNumber);
        $this->assertNotSame(1001, (int) $order->id);
        $calculation = $this->onlyCalculation();
        // The public order number and stores.legacy_store_id, never orders.id or stores.id.
        $this->assertSame([1001, self::STORE_ID], [(int) $calculation->order_id, (int) $calculation->store_id]);
        $this->assertSame(['25.000000', 2500, '0.000000', $this->usdId], [$calculation->amount_decimal, (int) $calculation->amount_cents, $calculation->shipping_cost, (int) $calculation->currency_id]);
        $this->assertSame('USD', json_decode($calculation->currency, true)['code']);
        $items = json_decode($calculation->items, true);
        $this->assertSame([$this->productId, 1], [$items[0]['productId'], (int) $items[0]['quantity']]);
        $this->assertSame('GROUND', json_decode($calculation->matched_rate, true)['service_type']);
        $this->assertSame('cash_on_delivery', json_decode($calculation->payload, true)['paymentMethodCode']);

        $this->getJson('/api/web/orders/order-detail?orderId=1001', [
            'X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test',
        ])->assertOk()->assertJsonPath('data.amountDecimal', 25);
    }

    public function test_card_order_records_one_calculation_and_retries_or_failed_attempts_add_none(): void
    {
        // Declined: nothing recorded.
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', ['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Declined.']], 402);
        $this->placeOrder(idempotencyKey: 'attempt-declined')->assertStatus(402);
        // 3D Secure pending: rolled back with the order.
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_3ds', 'requires_action'));
        $this->placeOrder(idempotencyKey: 'attempt-3ds')->assertOk()->assertJsonPath('status', 'requires_action');
        $this->assertSame(0, DB::table('order_calculations')->count());

        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_once', 'requires_capture'));
        $this->placeOrder()->assertOk()->assertJsonPath('status', true);
        // Retried checkout returns the same order and records nothing more.
        $this->stripeApi
            ->on('POST', '/v1/payment_intents', $this->intent('pi_once', 'requires_capture'), 200, ['Idempotent-Replayed' => 'true'])
            ->on('GET', '/v1/payment_intents/pi_once', $this->intent('pi_once', 'requires_capture'));
        $this->placeOrder()->assertOk()->assertJsonPath('message', 'Order already placed successfully.');

        $calculation = $this->onlyCalculation();
        $this->assertSame([1001, self::STORE_ID, '25.000000', 2500], [(int) $calculation->order_id, (int) $calculation->store_id, $calculation->amount_decimal, (int) $calculation->amount_cents]);

        // The storefront's later order-calculate call for the placed order adds no duplicate.
        $this->calculate(['orderId' => '1001'])->assertOk()->assertJsonPath('data.amountDecimal', 25);
        $this->assertSame(1, DB::table('order_calculations')->count());
    }

    public function test_checkout_session_webhook_records_one_calculation_despite_redelivery_and_the_browser_call(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();
        $this->assertSame(0, DB::table('order_calculations')->count());
        $this->paidSessionRoutes();

        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject())->assertOk();
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_cs_again')->assertOk();
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])->assertOk();

        $order = DB::table('orders')->first();
        $this->assertSame(1, DB::table('customers')->count(), 'Webhook redelivery and browser completion share one checkout customer.');
        $calculation = $this->onlyCalculation();
        $this->assertSame([(int) $order->order_number, self::STORE_ID], [(int) $calculation->order_id, (int) $calculation->store_id]);
        $this->assertSame('GBP', json_decode($calculation->currency, true)['code']);
        $this->assertSame(2500, (int) $calculation->amount_cents);
    }

    public function test_zero_padded_order_numbers_keep_their_calculation_in_detail_my_orders_and_order_calculate(): void
    {
        DB::table('store_settings')->update(['miscellaneous' => json_encode(['startingOrderNumber' => '0004'])]);
        $this->customerWithUser('ada@example.test');
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))->assertOk()->assertJsonPath('orderNumber', '0004');

        $this->assertSame(4, (int) $this->onlyCalculation()->order_id);
        $this->getJson('/api/web/orders/order-detail?orderId=0004', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->assertJsonPath('data.amountDecimal', 25);
        $myOrders = $this->getJson('/api/web/customers/my-orders', ['X-Store-Hash' => self::STORE_HASH])->assertOk()->json('orders');
        $this->assertCount(1, $myOrders);
        $this->assertEquals(25.0, $myOrders[0]['amountDecimal']);

        // order-calculate accepts the padded number (it used to fail validation) and adds no duplicate.
        $this->calculate(['orderId' => '0004'])->assertOk();
        $this->assertSame(1, DB::table('order_calculations')->count());
    }

    public function test_an_existing_order_without_a_calculation_shows_its_own_total_and_creates_no_row(): void
    {
        $this->customerWithUser('ada@example.test');
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery'))->assertOk();
        // Placed before this fix: no row.
        DB::table('order_calculations')->delete();

        $this->getJson('/api/web/orders/order-detail?orderId=1001', ['X-Store-Hash' => self::STORE_HASH])
            ->assertOk()->assertJsonPath('data.amountDecimal', 25);
        $myOrders = $this->getJson('/api/web/customers/my-orders', ['X-Store-Hash' => self::STORE_HASH])->assertOk()->json('orders');
        $this->assertEquals(25.0, $myOrders[0]['amountDecimal']);
        $this->assertSame(0, DB::table('order_calculations')->count(), 'Reading never creates a row.');
    }

    public function test_recorder_refuses_an_order_without_a_number_and_keeps_one_row_per_order_number(): void
    {
        $recorder = app(\App\Services\OrderCalculationRecorder::class);
        $order = new \App\Models\Order(['order_number' => null]);
        try {
            $recorder->recordPlacedOrder($order, self::STORE_ID, ['amount_decimal' => 1]);
            $this->fail('An order without a number must not be recorded.');
        } catch (\RuntimeException) {
        }

        $order->order_number = '0007';
        $recorder->recordPlacedOrder($order, self::STORE_ID, ['amount_decimal' => 1.5, 'amount_cents' => 150]);
        $recorder->recordPlacedOrder($order, self::STORE_ID, ['amount_decimal' => 2.5, 'amount_cents' => 250]);
        $recorder->recordPlacedOrder($order, self::STORE_ID + 1, ['amount_decimal' => 9, 'amount_cents' => 900]);

        $this->assertSame(1, DB::table('order_calculations')->where('order_id', 7)->where('store_id', self::STORE_ID)->count());
        $this->assertSame('2.500000', DB::table('order_calculations')->where('order_id', 7)->where('store_id', self::STORE_ID)->value('amount_decimal'));
        $this->assertSame('7', \App\Services\OrderCalculationRecorder::orderNumberKey('0007'));
        $this->assertSame('7', \App\Services\OrderCalculationRecorder::orderNumberKey(7));
    }

    // ================================================================
    // Audit fixes: place-order / order-calculate contracts and integrity
    // ================================================================

    public function test_place_order_validation_errors_are_422_with_field_errors_not_500(): void
    {
        $this->placeOrder(['email' => 'not-an-email', 'products' => []])
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonValidationErrors(['email', 'products']);

        $this->sessionStore();
        $this->createSession(['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame([], array_values(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST')));
    }

    public function test_declined_card_is_402_with_a_payment_declined_reason(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', ['error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds',
                'message' => 'Your card has insufficient funds.',
            ]], 402);

        $this->placeOrder()->assertStatus(402)
            ->assertJsonPath('status', false)
            ->assertJsonPath('reason', 'payment_declined')
            ->assertJsonPath('error', 'Your card has insufficient funds.')
            ->assertJsonPath('declineCode', 'insufficient_funds')
            ->assertJsonPath('declineCode', 'insufficient_funds');
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_three_d_secure_and_success_responses_share_one_structure(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_3ds', 'requires_action'));

        $this->placeOrder()->assertOk()
            // Legacy keys kept.
            ->assertJsonPath('status', 'requires_action')
            ->assertJsonPath('paymentIntentClientSecret', 'pi_3ds_secret')
            ->assertJsonPath('paymentIntentId', 'pi_3ds')
            // Same structure as the other responses.
            ->assertJsonPath('requiresAction', true)
            ->assertJsonPath('paymentIntentId', 'pi_3ds')
            ->assertJsonPath('paymentIntentClientSecret', 'pi_3ds_secret')
            ->assertJsonPath('orderNumber', null)
            ->assertJsonPath('nextAction.type', 'handle_card_action')
            ->assertJsonPath('nextAction.resubmitWith.paymentIntentId', 'pi_3ds');
        $this->assertSame(0, DB::table('orders')->count());

        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_3ds', $this->intent('pi_3ds', 'requires_capture'));
        $this->placeOrder(['paymentIntentId' => 'pi_3ds'])->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('requiresAction', false)
            ->assertJsonPath('orderNumber', '1001')
            ->assertJsonPath('orderNumber', '1001')
            ->assertJsonPath('orderNumbers', ['1001'])
            ->assertJsonPath('paymentIntentId', 'pi_3ds')
            ->assertJsonPath('paymentStatus', 'requires_capture')
            ->assertJsonPath('captureMethod', 'manual')
            // Stripe fraud data is for the merchant only.
            ->assertJsonPath('risk_score', null)
            ->assertJsonPath('risk_level', null)
            // The order body is the storefront shape: no merchant-only fields.
            ->assertJsonMissingPath('data.0.ipAddress')
            ->assertJsonPath('data.0.staffNotes', null)
            ->assertJsonMissingPath('data.0.payment.payment_intent_id')
            ->assertJsonMissingPath('data.0.payment.risk_score');
        // The merchant still has it.
        $this->assertSame(12, (int) DB::table('payments')->value('risk_score'));
    }

    public function test_selected_currency_exchange_rate_is_optional_and_never_prices_the_order(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test'];

        $this->calculate(['selectedCurrency' => ['id' => $this->usdId]])->assertOk()->assertJsonPath('data.amount', 2500);
        $this->calculate(['selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 999]])->assertOk()->assertJsonPath('data.amount', 2500);

        $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'selectedCurrency' => ['id' => $this->usdId],
        ]), $headers)->assertOk()->assertJsonPath('status', true);
        $this->assertEquals(25.0, (float) DB::table('orders')->value('total_amount'));
    }

    public function test_retried_offline_order_with_the_same_idempotency_key_returns_the_first_order(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test', 'Idempotency-Key' => 'offline-attempt-1'];
        $payload = $this->offlinePayload('cash_on_delivery', 'Cash on delivery');

        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertOk()
            ->assertJsonPath('message', 'Order placed successfully.')
            ->assertJsonPath('orderNumber', '1001');
        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertOk()
            ->assertJsonPath('message', 'Order already placed successfully.')
            ->assertJsonPath('orderNumber', '1001')
            ->assertJsonPath('data.0.orderNumber', '1001');

        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(9, (int) DB::table('products')->value('current_stock'));

        // The key belongs to that checkout: reusing it for another one is refused.
        $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'products' => [['product_id' => $this->productId, 'quantity' => 2]], 'amount' => 5000,
        ]), $headers)->assertStatus(409)->assertJsonPath('reason', 'idempotency_key_reused');
        $this->assertSame(1, DB::table('orders')->count());

        // Another shopper using the same key is a separate checkout.
        $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'email' => 'someone.else@example.test',
        ]), array_replace($headers, ['X-Session-ID' => 'another-guest']))->assertOk()
            ->assertJsonPath('message', 'Order placed successfully.')
            ->assertJsonPath('orderNumber', '1002');
    }

    public function test_offline_double_submit_without_a_key_is_one_order_but_the_cart_can_be_ordered_again_later(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test'];
        $payload = $this->offlinePayload('cash_on_delivery', 'Cash on delivery');

        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertOk()->assertJsonPath('orderNumber', '1001');
        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertOk()
            ->assertJsonPath('message', 'Order already placed successfully.')
            ->assertJsonPath('orderNumber', '1001');
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('billing_information')->count(), 'A duplicate offline submission does not create another billing record.');
        $this->assertSame(1, DB::table('customers')->count());

        $this->travel(\App\Services\OfflineCheckoutIdempotency::FINGERPRINT_WINDOW_SECONDS + 5)->seconds();
        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertOk()
            ->assertJsonPath('message', 'Order placed successfully.')
            ->assertJsonPath('orderNumber', '1002');
        $this->assertSame(2, DB::table('orders')->count());
        $this->assertSame(2, DB::table('billing_information')->count(), 'Each new order gets one related billing record.');
        $this->assertSame(1, DB::table('customers')->count(), 'A later offline order with the same email reuses the guest customer.');
    }

    public function test_a_failed_offline_checkout_does_not_block_its_retry(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test', 'Idempotency-Key' => 'offline-stock'];
        DB::table('products')->update(['current_stock' => 0, 'track_inventory' => 1]);

        $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery'), $headers)
            ->assertStatus(422);
        $this->assertSame(0, DB::table('checkout_idempotency_keys')->count(), 'The claim is rolled back with the failed order.');

        DB::table('products')->update(['current_stock' => 5]);
        $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery'), $headers)
            ->assertOk()->assertJsonPath('message', 'Order placed successfully.');
    }

    public function test_a_guest_checkout_is_never_attached_to_the_registered_account_with_that_email(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $accountCustomerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => 'grace@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $accountUserId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $accountCustomerId, 'name' => 'Grace Hopper',
            'email' => 'grace@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test'];

        foreach (['guest-1', 'guest-2'] as $attempt) {
            $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
                'email' => 'Grace@Example.test', 'comments' => $attempt,
            ]), $headers + ['Idempotency-Key' => $attempt])->assertOk()->assertJsonPath('status', true);
        }

        $orders = DB::table('orders')->orderBy('id')->get();
        $this->assertCount(2, $orders);
        foreach ($orders as $order) {
            $this->assertNull($order->user_id, 'A guest order must not belong to the account.');
            $this->assertNotSame($accountCustomerId, (int) $order->customer_id);
            $this->assertSame('guest', $order->user_type);
        }
        // One guest customer, reused for the same email.
        $this->assertSame((int) $orders[0]->customer_id, (int) $orders[1]->customer_id);
        $this->assertSame(2, DB::table('customers')->count());
        $this->assertSame('guest', DB::table('customers')->where('id', $orders[0]->customer_id)->value('user_type'));
        $this->assertSame($accountCustomerId, (int) DB::table('users')->where('id', $accountUserId)->value('customer_id'));
    }

    public function test_authenticated_checkout_uses_the_authenticated_customers_id_not_the_submitted_email(): void
    {
        $customerId = $this->customerWithUser('registered@example.test');
        $userId = (int) DB::table('users')->where('customer_id', $customerId)->value('id');
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $this->placeOrder($this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'email' => 'someone-else@example.test',
        ]))->assertOk()->assertJsonPath('status', true);

        $order = DB::table('orders')->first();
        $this->assertSame($customerId, (int) $order->customer_id);
        $this->assertSame($userId, (int) $order->user_id);
        $this->assertSame('1 Test Street', json_decode((string) $order->billing_address, true)['addressLine1']);
        $this->assertSame($customerId, (int) DB::table('billing_information')->where('id', $order->billing_information_id)->value('customer_id'));
        $this->assertSame(1, DB::table('customers')->count());
    }

    public function test_guest_checkout_normalizes_email_reuses_customer_and_preserves_existing_details(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);

        $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'email' => '  ADA@Example.test  ', 'firstName' => 'Ada', 'phone' => '111-1111',
        ]), ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-normalize', 'Idempotency-Key' => 'guest-normalize-1'])
            ->assertOk()->assertJsonPath('status', true);

        foreach ([['Ada@example.test', 'guest-normalize-2'], [' ada@example.test ', 'guest-normalize-3']] as [$email, $key]) {
            $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
                'email' => $email, 'firstName' => 'Replacement', 'phone' => null, 'addressLine1' => '2 Changed Street',
            ]), ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-normalize', 'Idempotency-Key' => $key])
                ->assertOk()->assertJsonPath('status', true);
        }

        $this->postJson('/api/web/orders/place-order', $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'email' => 'different@example.test',
        ]), ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-normalize', 'Idempotency-Key' => 'guest-normalize-4'])
            ->assertOk()->assertJsonPath('status', true);

        $orders = DB::table('orders')->orderBy('id')->get();
        $this->assertCount(4, $orders);
        $this->assertSame($orders[0]->customer_id, $orders[1]->customer_id);
        $this->assertSame($orders[0]->customer_id, $orders[2]->customer_id);
        $this->assertNotSame((int) $orders[0]->customer_id, (int) $orders[3]->customer_id);
        $this->assertSame(2, DB::table('customers')->count());

        $customer = DB::table('customers')->where('id', $orders[0]->customer_id)->first();
        $this->assertSame('ada@example.test', $customer->email);
        $this->assertSame('Ada', $customer->first_name);
        $this->assertSame('111-1111', $customer->phone);
        $this->assertSame(self::STORE_ID, (int) $customer->store_id);
    }

    public function test_guest_customer_resolution_is_store_scoped_and_serializes_concurrent_creates(): void
    {
        $resolver = new \App\Services\GuestCheckoutCustomerResolver();
        $first = $resolver->resolveOrCreate(self::STORE_ID, 'same@example.test', ['first_name' => 'First']);
        $heldConnection = DB::connection('tenant');
        $heldPdo = $heldConnection->getPdo();
        $historicalDuplicate = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'email' => ' SAME@EXAMPLE.TEST ', 'user_type' => 'guest',
            'first_name' => 'Historical duplicate', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // A second MySQL session representing another worker cannot pass the
        // same store/email lock while the first checkout has not completed.
        DB::purge('tenant');
        $competitor = new \App\Services\GuestCheckoutCustomerResolver(0);
        $contended = false;
        try {
            $competitor->resolveOrCreate(self::STORE_ID, 'SAME@example.test', ['first_name' => 'Second']);
        } catch (\RuntimeException) {
            $contended = true;
        } finally {
            $heldPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([
                'nts_guest_customer_' . substr(hash('sha256', DB::connection('tenant')->getDatabaseName() . "\0" . self::STORE_ID . "\0same@example.test"), 0, 40),
            ]);
            $resolver->releaseLocks();
        }
        $this->assertTrue($contended, 'A concurrent worker must wait or fail safely rather than insert a second customer.');

        $sameStore = $competitor->resolveOrCreate(self::STORE_ID, 'same@example.test', ['first_name' => 'Changed']);
        $otherStore = $competitor->resolveOrCreate(self::STORE_ID + 1, 'same@example.test', ['first_name' => 'Other Store']);
        $competitor->releaseLocks();

        $this->assertSame($first->id, $sameStore->id);
        $this->assertNotSame($sameStore->id, $otherStore->id);
        $this->assertSame('First', DB::table('customers')->where('id', $first->id)->value('first_name'));
        $this->assertSame(2, DB::table('customers')->where('store_id', self::STORE_ID)->whereRaw('LOWER(TRIM(email)) = ?', ['same@example.test'])->count());
        $this->assertSame(1, DB::table('customers')->where('store_id', self::STORE_ID + 1)->whereRaw('LOWER(TRIM(email)) = ?', ['same@example.test'])->count());
        $this->assertSame([self::STORE_ID, self::STORE_ID, self::STORE_ID + 1], DB::table('customers')->whereRaw('LOWER(TRIM(email)) = ?', ['same@example.test'])->orderBy('store_id')->orderBy('id')->pluck('store_id')->all());
        $this->assertSame('Historical duplicate', DB::table('customers')->where('id', $historicalDuplicate)->value('first_name'), 'Historical duplicate rows remain untouched.');
    }

    public function test_multi_address_offline_checkout_is_one_order_with_a_consignment_per_address(): void
    {
        $this->offlineMethod('cash_on_delivery', 'Cash on delivery', ['delivery_information' => 'Pay the courier.']);
        $this->shippingCharge(5.0);
        $destination = fn (string $firstName, string $addressLine1, int $quantity) => [
            'firstName' => $firstName, 'lastName' => 'Lovelace', 'addressLine1' => $addressLine1,
            'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            'methodId' => 1, 'serviceType' => 'GROUND', 'destination' => ['countryCode' => 'GB', 'postalCode' => 'N1'],
            'products' => [['product_id' => $this->productId, 'quantity' => $quantity]],
        ];
        $destinations = [
            $destination('Ada', '1 Ada Street', 1),
            $destination('Byron', '2 Byron Road', 2),
        ];
        $payload = $this->offlinePayload('cash_on_delivery', 'Cash on delivery', [
            'isMultiAddress' => true,
            'destinations' => $destinations,
            'amount' => 8500,
        ]);
        $this->calculate($payload)->assertOk()->assertJsonPath('data.amount', 8500);

        // BigCommerce: one order number for the whole checkout.
        $this->placeOrder($payload)->assertOk()->assertJsonPath('orderNumbers', ['1001']);
        $order = DB::table('orders')->sole();
        $this->assertSame(1, (int) $order->is_multi_address);
        $this->assertSame('Ada Lovelace', json_decode((string) $order->billing_address, true)['name']);
        $this->assertSame(1, DB::table('billing_information')->count());

        $consignments = DB::table('order_consignments')->where('order_id', $order->id)->orderBy('sequence')->get();
        $this->assertSame([1, 2], $consignments->pluck('sequence')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['1 Ada Street', '2 Byron Road'], $consignments->pluck('address_line_1')->all());
        $this->assertSame(['Ada', 'Byron'], $consignments->pluck('first_name')->all());

        // Every item belongs to its address's consignment.
        $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get();
        $this->assertSame([1, 2], $items->pluck('quantity')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($consignments->pluck('id')->all(), $items->pluck('consignment_id')->all());
        $this->assertSame(0, DB::table('payments')->count(), 'Offline orders do not create Stripe payments.');
    }

    public function test_multi_address_checkout_is_one_order_with_one_payment_for_the_charge(): void
    {
        $this->shippingCharge(5.0);
        $destination = fn (string $name, int $quantity) => [
            'firstName' => $name, 'lastName' => 'Lovelace', 'addressLine1' => '1 Test Street',
            'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            'methodId' => 1, 'serviceType' => 'GROUND', 'destination' => ['countryCode' => 'GB', 'postalCode' => 'N1'],
            'products' => [['product_id' => $this->productId, 'quantity' => $quantity]],
        ];
        $multi = [
            'isMultiAddress' => true,
            'destinations' => [$destination('Ada', 1), $destination('Byron', 2)],
        ];
        // 25 + 5 and 50 + 5: 85.00 charged once.
        $this->calculate($multi)->assertOk()->assertJsonPath('data.amount', 8500);

        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', array_replace($this->intent('pi_ok', 'requires_capture'), ['amount' => 8500]));
        $this->placeOrder($multi + ['amount' => 8500])->assertOk()
            ->assertJsonPath('orderNumbers', ['1001']);

        // One order holds the whole charge; each consignment keeps its own shipping.
        $order = DB::table('orders')->sole();
        $this->assertEquals(85.0, (float) $order->total_amount);
        $this->assertEquals(10.0, (float) $order->shipping_cost);
        $this->assertSame(
            [5.0, 5.0],
            DB::table('order_consignments')->where('order_id', $order->id)->orderBy('sequence')->pluck('shipping_cost')->map(fn ($v) => (float) $v)->all()
        );
        $this->assertEquals(85.0, (float) DB::table('payments')->value('amount'));
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(8500, (int) $this->stripeRequestTo('POST', '/v1/payment_intents')[1]['params']['amount']);
        // One calculation row for the one order.
        $this->assertSame(
            [8500],
            DB::table('order_calculations')->orderBy('id')->pluck('amount_cents')->map(fn ($v) => (int) $v)->all()
        );
    }

    public function test_multi_address_discounts_are_shared_so_order_totals_add_up_to_the_charge(): void
    {
        $controller = app(OrderController::class);
        $allocate = (new \ReflectionClass($controller))->getMethod('allocateDestinationTotals');
        $allocate->setAccessible(true);

        // 30 + 55 - 10 coupon - 0.01 manual = 74.99
        $shares = $allocate->invoke($controller, [30.0, 55.0], 74.99, 10.0, 0.01, 2);
        $this->assertEqualsWithDelta(74.99, $shares[0]['total'] + $shares[1]['total'], 0.00001);
        $this->assertEqualsWithDelta(10.0, $shares[0]['coupon'] + $shares[1]['coupon'], 0.00001);
        $this->assertEqualsWithDelta(0.01, $shares[0]['manual'] + $shares[1]['manual'], 0.00001);
        $this->assertSame(3.53, $shares[0]['coupon']);

        // Discount larger than the goods: every order is free.
        $free = $allocate->invoke($controller, [30.0, 55.0], 0.0, 100.0, 0.0, 2);
        $this->assertSame([0.0, 0.0], [$free[0]['total'], $free[1]['total']]);
    }

    public function test_postal_code_and_country_code_aliases_reach_the_shipping_quote(): void
    {
        $seen = [];
        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldReceive('withinQuote')->andReturnUsing(fn (callable $work) => $work());
        $shipping->shouldReceive('getCheckoutShippingRates')->andReturnUsing(function ($destination) use (&$seen) {
            $seen[] = $destination;

            return ['success' => true, 'rates' => [['method_id' => 1, 'service_type' => 'GROUND', 'display_name' => 'Ground', 'total_charge' => 0.0]]];
        });
        $this->app->instance(ShippingRateService::class, $shipping);

        $this->calculate(['destination' => ['countryCode' => 'GB', 'postalCode' => 'N1 9GU', 'state' => 'LDN', 'city' => 'London']])->assertOk();
        $this->assertSame('GB', $seen[0]['country_code']);
        $this->assertSame('N1 9GU', $seen[0]['postal_code']);

        // Multi-address: state, city and postal code are no longer dropped.
        $this->calculate([
            'isMultiAddress' => true,
            'destinations' => [[
                'methodId' => 1, 'destination' => ['countryCode' => 'GB', 'state' => 'LDN', 'city' => 'London', 'postalCode' => 'N1 9GU'],
                'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            ]],
        ])->assertOk();
        $multi = end($seen);
        $this->assertSame(['GB', 'LDN', 'London', 'N1 9GU'], [$multi['country_code'], $multi['state'], $multi['city'], $multi['postal_code']]);
    }

    public function test_order_calculate_records_only_the_callers_own_order(): void
    {
        $ownerId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $draftId = DB::table('orders')->insertGetId([
            'store_id' => self::STORE_ID, 'user_id' => $ownerId, 'is_draft' => 1, 'status' => 'Draft',
            'total_amount' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // A guest (or anyone else) naming that draft writes nothing.
        $this->calculate(['orderId' => (string) $draftId])->assertOk()->assertJsonPath('data.calculationRecorded', false);
        $this->assertSame(0, DB::table('order_calculations')->count());

        $this->actingAs(User::findOrFail($ownerId), 'sanctum');
        $this->calculate(['orderId' => (string) $draftId])->assertOk()->assertJsonPath('data.calculationRecorded', true);
        $this->assertSame(1, DB::table('order_calculations')->count());
    }

    public function test_a_quote_token_from_another_store_is_refused(): void
    {
        $userId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Owner', 'email' => 'owner@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::findOrFail($userId), 'sanctum');
        $token = rtrim(strtr(base64_encode(\Illuminate\Support\Facades\Crypt::encryptString(json_encode([
            'exp' => time() + 600, 'store_id' => 99, 'order_id' => 1, 'user_id' => $userId,
        ]))), '+/', '-_'), '=');

        $this->postJson('/api/web/cart/load-saved-quote', ['quoteToken' => $token], ['X-Store-Hash' => self::STORE_HASH])
            ->assertStatus(403)
            ->assertJsonPath('message', 'This quote belongs to another store.');
    }

    private function onlyCalculation(): object
    {
        $this->assertSame(1, DB::table('order_calculations')->count());

        return DB::table('order_calculations')->first();
    }

    private function calculate(array $overrides = [])
    {
        return $this->postJson('/api/web/orders/order-calculate', array_replace([
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'method_id' => 1,
            'service_type' => 'GROUND',
            'destination' => ['country_code' => 'GB'],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], $overrides), ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test']);
    }

    /** A guest's cart item, its shipping selection and its saved checkout form. */
    private function guestCheckoutData(string $sessionId, int $storeId = self::STORE_ID, $createdAt = null): array
    {
        $createdAt ??= now();
        $cartId = DB::table('carts')->insertGetId([
            'store_id' => $storeId, 'session_id' => $sessionId, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $rateId = DB::table('cart_shipping_rates')->insertGetId([
            'store_id' => $storeId, 'session_id' => $sessionId, 'cart_ids' => json_encode([$cartId]),
            'country' => 'GB', 'state' => 'LDN', 'city' => 'London', 'zip' => 'N1',
            'method_type' => 'flat_rate', 'total_charge' => 0, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $formId = DB::table('checkout_form_data')->insertGetId([
            'store_id' => $storeId, 'session_id' => $sessionId,
            'billing_form_data' => json_encode(['firstName' => 'Ada']), 'shipping_form_data' => json_encode(['zip' => 'N1']),
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return ['cart' => $cartId, 'rate' => $rateId, 'form' => $formId];
    }

    private function assertGuestCheckoutCleared(array $rows): void
    {
        $this->assertNotNull(DB::table('carts')->where('id', $rows['cart'])->value('deleted_at'), 'cart item soft deleted');
        $this->assertFalse(DB::table('cart_shipping_rates')->where('id', $rows['rate'])->exists(), 'shipping selection removed');
        $this->assertFalse(DB::table('checkout_form_data')->where('id', $rows['form'])->exists(), 'checkout form removed');
    }

    private function assertGuestCheckoutKept(array $rows): void
    {
        $this->assertNull(DB::table('carts')->where('id', $rows['cart'])->value('deleted_at'), 'cart item kept');
        $this->assertTrue(DB::table('cart_shipping_rates')->where('id', $rows['rate'])->exists(), 'shipping selection kept');
        $this->assertTrue(DB::table('checkout_form_data')->where('id', $rows['form'])->exists(), 'checkout form kept');
    }

    // ================================================================
    // Stripe Checkout Sessions
    // ================================================================

    public function test_checkout_session_is_created_on_the_connected_account_with_the_repriced_total(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture', 'adaptive_pricing_enabled' => true]);

        $response = $this->createSession()->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.sessionId', 'cs_test_1')
            ->assertJsonPath('data.clientSecret', 'cs_test_1_secret_abc');

        [$index, $request] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame('Bearer sk_test_connect_platform', $this->stripeApi->authorizationFor($index));
        $params = $request['params'];
        // The Checkout Elements mode under the name the installed SDK's API
        // version accepts ("custom" before API dahlia, "elements" after).
        $this->assertSame([\App\Services\StripeCheckoutSessionService::elementsUiMode(), 'payment'], [$params['ui_mode'], $params['mode']]);
        $this->assertSame('gbp', $params['line_items'][0]['price_data']['currency']);
        $this->assertSame(2500, (int) $params['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame(1, (int) $params['line_items'][0]['quantity']);
        $this->assertSame(['card', 'link'], $params['payment_method_types']);
        $this->assertContains($params['adaptive_pricing']['enabled'], [true, 'true']);
        $this->assertArrayNotHasKey('customer_email', $params);
        $this->assertArrayNotHasKey('capture_method', $params['payment_intent_data'] ?? []);
        $this->assertStringEndsWith('/checkout/complete?session_id={CHECKOUT_SESSION_ID}', $params['return_url']);

        $pending = DB::table('stripe_checkout_sessions')->first();
        $this->assertSame(['cs_test_1', 'acct_gb', 0, 'GBP', 2500, 'automatic', 'pending'], [
            $pending->stripe_session_id, $pending->stripe_account_id, (int) $pending->livemode,
            $pending->currency, (int) $pending->amount, $pending->capture_method, $pending->status,
        ]);
        // Only what verification, webhooks and recovery read.
        $this->assertSame(['storeId' => '4', 'pendingCheckoutId' => $pending->reference], $params['metadata']);
        $this->assertSame($params['metadata'], $params['payment_intent_data']['metadata']);
        // The product as its own line (no shipping charged, so no shipping line).
        $this->assertCount(1, $params['line_items']);
        $this->assertSame('Widget', $params['line_items'][0]['price_data']['product_data']['name']);
        // The stored payload is encrypted (it holds the shopper's address).
        $this->assertStringNotContainsString('ada@example.test', (string) $pending->payload);
        // Nothing else was written.
        $this->assertSame([0, 0, 10], [DB::table('orders')->count(), DB::table('payments')->count(), (int) DB::table('products')->value('current_stock')]);
        $this->assertNotNull($response->json('data.clientSecret'));
    }

    public function test_checkout_session_rejects_a_browser_amount_or_currency_that_does_not_match_the_server(): void
    {
        $this->sessionStore();

        $this->createSession(['amount' => 999])->assertStatus(422)->assertJsonPath('calculated', 2500);
        $this->createSession(['stripeCurrency' => 'USD'])->assertStatus(422)->assertJsonPath('chargeCurrency', 'GBP');
        $this->createSession(['paymentMethodCode' => 'cash_on_delivery'])->assertStatus(422);

        $this->assertNull($this->stripeRequestTo('POST', '/v1/checkout/sessions', required: false));
        $this->assertSame(0, DB::table('stripe_checkout_sessions')->count());
    }

    public function test_place_order_creates_the_order_of_a_paid_session_once(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();
        $this->paidSessionRoutes();

        $first = $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])
            ->assertOk()->assertJsonPath('status', true)->assertJsonPath('message', 'Order placed successfully.');
        $orderNumber = $first->json('orderNumber');
        $this->assertNotNull($orderNumber);
        $this->assertSame($orderNumber, $first->json('data.0.orderNumber'));

        // Session and intent are read on the session's own account.
        foreach (['/v1/checkout/sessions/cs_test_1', '/v1/payment_intents/pi_gb'] as $path) {
            [$index] = $this->stripeRequestTo('GET', $path);
            $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        }
        $this->assertNull($this->stripeRequestTo('POST', '/v1/payment_intents', required: false));

        $payment = DB::table('payments')->first();
        $this->assertSame(['pi_gb', 'cs_test_1', 'completed', 'acct_gb', 'GBP', 'USD', 3100], [
            $payment->stripe_session_id, $payment->stripe_checkout_session_id, $payment->payment_status,
            $payment->stripe_account_id, $payment->stripe_currency, $payment->presentment_currency, (int) $payment->presentment_amount,
        ]);
        // Only manual_payment creates an order awaiting fulfillment; Stripe orders start awaiting payment.
        $this->assertSame('Awaiting Payment', DB::table('orders')->value('status'));
        $this->assertSame(9, (int) DB::table('products')->value('current_stock'));
        $sessionOrder = DB::table('orders')->first();
        $this->assertSame('1 Test Street', json_decode((string) $sessionOrder->billing_address, true)['addressLine1']);
        $pending = DB::table('stripe_checkout_sessions')->first();
        $this->assertSame(['completed', (int) DB::table('orders')->value('id'), 'pi_gb'], [$pending->status, (int) $pending->order_id, $pending->payment_intent_id]);
        $this->assertSame('guest-session-from-test', DB::table('orders')->value('session_id'));
        $this->assertNull($pending->payload);
        $this->getJson('/api/web/orders/order-detail?orderId=' . $orderNumber, [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ])->assertOk()->assertJsonPath('data.billingAddress.addressLine1', '1 Test Street');

        // Retried place-order and a late webhook return the same order.
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])
            ->assertOk()->assertJsonPath('orderNumber', $orderNumber)->assertJsonPath('message', 'Order already placed successfully.');
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject())->assertOk();
        $this->assertSame([1, 1, 9], [DB::table('orders')->count(), DB::table('payments')->count(), (int) DB::table('products')->value('current_stock')]);

        // Another shopper cannot claim it.
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1', 'email' => 'someone@example.test'])->assertStatus(403);
    }

    public function test_webhook_creates_the_order_when_place_order_never_arrives(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();
        $this->paidSessionRoutes();

        // Unsigned or wrongly signed events are refused.
        $this->postJson('/api/stripe/connect/webhook', ['type' => 'checkout.session.completed'], ['Stripe-Signature' => 't=1,v1=bad'])->assertStatus(400);
        $this->assertSame(0, DB::table('orders')->count());

        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject())->assertOk();
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame('guest-session-from-test', DB::table('stripe_checkout_sessions')->value('cart_session_id'));
        $this->assertSame('guest-session-from-test', DB::table('orders')->value('session_id'));
        $orderNumber = DB::table('orders')->value('order_number');
        $this->assertSame('cs_test_1', DB::table('payments')->value('stripe_checkout_session_id'));
        $this->assertSame('completed', DB::table('stripe_checkout_sessions')->value('status'));

        // Redelivery and the late browser call do not duplicate it.
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_cs_again')->assertOk();
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])
            ->assertOk()->assertJsonPath('orderNumber', $orderNumber);
        $this->assertSame([1, 1], [DB::table('orders')->count(), DB::table('payments')->count()]);
        $this->assertSame(1, DB::table('billing_information')->count(), 'Webhook redelivery and browser retry do not duplicate billing records.');
    }

    public function test_unpaid_failed_and_expired_sessions_never_create_an_order(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();
        $this->stripeApi
            ->on('GET', '/v1/checkout/sessions/cs_test_1', $this->sessionObject(['status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null]));

        // Not paid yet: place-order refuses, nothing is written.
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])
            ->assertStatus(409)->assertJsonPath('reason', 'session_not_complete');

        // Delayed method: completed but unpaid waits for the async result.
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(['payment_status' => 'unpaid']), 'evt_unpaid')->assertOk();
        $this->assertSame('awaiting_payment', DB::table('stripe_checkout_sessions')->value('status'));
        $this->signedConnectWebhook('checkout.session.async_payment_failed', $this->sessionObject(['payment_status' => 'unpaid']), 'evt_failed')->assertOk();
        $pending = DB::table('stripe_checkout_sessions')->first();
        $this->assertSame(['failed', null], [$pending->status, $pending->payload]);

        // A failed checkout cannot be completed afterwards.
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])->assertStatus(409);
        $this->assertSame([0, 0, 10], [DB::table('orders')->count(), DB::table('payments')->count(), (int) DB::table('products')->value('current_stock')]);

        // Expiry drops a second, abandoned session.
        $this->stripeApi->on('POST', '/v1/checkout/sessions', ['id' => 'cs_test_2', 'object' => 'checkout.session', 'client_secret' => 'cs_test_2_secret', 'expires_at' => time() + 86400]);
        $this->createSession()->assertOk();
        $this->signedConnectWebhook('checkout.session.expired', ['id' => 'cs_test_2', 'object' => 'checkout.session', 'status' => 'expired',
            'metadata' => ['storeId' => (string) self::STORE_ID]], 'evt_expired')->assertOk();
        $expired = DB::table('stripe_checkout_sessions')->where('stripe_session_id', 'cs_test_2')->first();
        $this->assertSame(['expired', null], [$expired->status, $expired->payload]);
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_authorize_only_session_keeps_manual_capture_and_adaptive_pricing_off(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_only', 'adaptive_pricing_enabled' => true]);
        $this->createSession()->assertOk();

        [, $request] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertSame('manual', $request['params']['payment_intent_data']['capture_method']);
        $this->assertContains($request['params']['adaptive_pricing']['enabled'], [false, 'false']);
        $this->assertSame('manual', DB::table('stripe_checkout_sessions')->value('capture_method'));

        // Manual capture: the session completes as "unpaid" with the
        // intent authorized; the order is created as authorized.
        $this->paidSessionRoutes(['payment_status' => 'unpaid'], 'requires_capture');
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])
            ->assertOk()->assertJsonPath('captureMethod', 'manual');
        $this->assertSame('authorized', DB::table('payments')->value('payment_status'));
        $this->assertSame('Awaiting Payment', DB::table('orders')->value('status'));
    }

    public function test_explicit_platform_mode_creates_sessions_on_the_platform_account(): void
    {
        // STRIPE_CONNECT_ENABLED off: the store is in platform mode.
        $this->stripeApi->on('POST', '/v1/checkout/sessions', ['id' => 'cs_test_1', 'object' => 'checkout.session', 'client_secret' => 'cs_test_1_secret_abc', 'expires_at' => time() + 86400]);

        $this->createSession(['currency' => 'USD', 'stripeCurrency' => 'USD'], $this->usdId)->assertOk();

        [$index, $request] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertNull($this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame('Bearer sk_test_legacy_platform', $this->stripeApi->authorizationFor($index));
        $this->assertSame(['card'], $request['params']['payment_method_types']);
        $this->assertSame('manual', $request['params']['payment_intent_data']['capture_method']);
        $this->assertNull(DB::table('stripe_checkout_sessions')->value('stripe_account_id'));
    }

    public function test_link_payment_method_is_charged_on_the_connected_account_only_when_link_is_effective(): void
    {
        $this->sessionStore();
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_link', ['id' => 'pm_link', 'object' => 'payment_method', 'type' => 'link', 'billing_details' => ['address' => []]])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp', 'pm_link'));

        $this->placeOrder(['paymentMethodId' => 'pm_link', 'paymentMethod' => 'Link (Via Stripe)', 'paymentMethodCode' => 'stripe',
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertOk()->assertJsonPath('status', true);

        [$index, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame(['card', 'link'], $intent['params']['payment_method_types']);
        $this->assertSame('pm_link', $intent['params']['payment_method']);

        // Link switched off for the store: a Link PaymentMethod is refused
        // before any write, and never sent to Stripe as a card.
        $this->stripeSettingsFor('GBP', ['stripe_link_enabled' => false]);
        $before = $this->stripeRequestCount('POST', '/v1/payment_intents');
        $this->placeOrder(['paymentMethodId' => 'pm_link', 'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]], 'checkout-attempt-2')
            ->assertStatus(422);
        $this->assertSame($before, $this->stripeRequestCount('POST', '/v1/payment_intents'));
        $this->assertSame(1, DB::table('orders')->count());
    }

    /** Connect mode, GBP on acct_gb with Link active on the account and on in settings. */
    // ---------------------------------------------- session status (read-only)

    public function test_session_status_reports_stripes_state_and_never_creates_the_order(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();

        // Open and unpaid.
        $this->stripeApi->on('GET', '/v1/checkout/sessions/cs_test_1', $this->sessionObject(['status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null]));
        $this->sessionStatus()->assertOk()
            ->assertJsonPath('data.sessionId', 'cs_test_1')
            ->assertJsonPath('data.checkoutStatus', 'pending')
            ->assertJsonPath('data.stripeStatus', 'open')
            ->assertJsonPath('data.paymentStatus', 'unpaid')
            ->assertJsonPath('data.paid', false)
            ->assertJsonPath('data.reason', 'session_not_complete')
            ->assertJsonPath('data.currency', 'GBP')
            ->assertJsonPath('data.amount', 2500)
            ->assertJsonPath('data.amountDecimal', '25.00')
            ->assertJsonPath('data.orderNumber', null);

        // Paid: reported, but the order is still created only by place-order or the webhook.
        $this->paidSessionRoutes();
        $this->sessionStatus()->assertOk()
            ->assertJsonPath('data.paid', true)
            ->assertJsonPath('data.paymentIntentStatus', 'succeeded')
            ->assertJsonPath('data.orderCreated', false)
            ->assertJsonPath('data.presentmentCurrency', 'USD')
            ->assertJsonPath('data.presentmentAmount', 3100);
        $this->sessionStatus()->assertOk();
        $this->assertSame([0, 0, 0], [DB::table('orders')->count(), DB::table('payments')->count(), DB::table('order_calculations')->count()]);

        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])->assertOk();
        $this->sessionStatus()->assertOk()
            ->assertJsonPath('data.checkoutStatus', 'completed')
            ->assertJsonPath('data.orderCreated', true)
            ->assertJsonPath('data.orderNumber', '1001')
            ->assertJsonPath('data.paymentIntentId', 'pi_gb')
            ->assertJsonPath('data.presentmentAmount', 3100);
        $this->assertSame([1, 1, 1], [DB::table('orders')->count(), DB::table('payments')->count(), DB::table('order_calculations')->count()]);
    }

    public function test_session_status_is_only_for_the_shopper_who_started_the_checkout(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        // The storefront sends the session ID quoted.
        $this->postJson('/api/web/checkout/stripe-session', $this->sessionPayload(), [
            'X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => '"guest-session-from-test"',
        ])->assertOk();
        $this->paidSessionRoutes();

        $this->sessionStatus(session: 'guest-session-from-test')->assertOk();
        $this->sessionStatus(session: 'another-guest-session')->assertNotFound();
        $this->sessionStatus(session: null)->assertNotFound();
        $this->sessionStatus(session: null, query: '?email=ADA@example.test')->assertOk();
        $this->sessionStatus(session: null, query: '?email=someone@example.test')->assertNotFound();
        $this->sessionStatus('cs_test_unknown')->assertNotFound();
        $this->getJson('/api/web/checkout/stripe-session/not-a-session', ['X-Store-Hash' => self::STORE_HASH])->assertNotFound();
        // A signed-in shopper is not the guest who paid.
        $this->customerWithUser('grace@example.test');
        $this->sessionStatus(session: null)->assertNotFound();
    }

    public function test_session_status_marks_expiry_and_reports_stripe_outages_without_changing_anything(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();

        $this->stripeApi->on('GET', '/v1/checkout/sessions/cs_test_1', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down.']], 500);
        $this->sessionStatus()->assertStatus(503)
            ->assertJsonPath('status', false)
            ->assertJsonPath('data.checkoutStatus', 'pending');
        $this->assertSame('pending', DB::table('stripe_checkout_sessions')->value('status'));

        $this->stripeApi->on('GET', '/v1/checkout/sessions/cs_test_1', $this->sessionObject(['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null]));
        $this->sessionStatus()->assertOk()
            ->assertJsonPath('data.checkoutStatus', 'expired')
            ->assertJsonPath('data.stripeStatus', 'expired')
            ->assertJsonPath('data.paid', false);
        $pending = DB::table('stripe_checkout_sessions')->first();
        $this->assertSame(['expired', null], [$pending->status, $pending->payload]);
        $this->assertSame(0, DB::table('orders')->count());
    }

    // ---------------------------------------------- currencies and accounts

    public function test_sessions_are_created_in_each_charge_currency_with_its_own_minor_unit(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        DB::table('currencies')->insert([
            $this->currencyRow('EUR', 0.9, 2),
            $this->currencyRow('PKR', 280, 2),
            $this->currencyRow('JPY', 150, 0),
            $this->currencyRow('UGX', 3700, 0),
        ]);
        // The product costs 25.00 USD (default currency).
        $cases = [
            'USD' => [2500, 'usd'],
            'EUR' => [2250, 'eur'],      // 22.50
            'GBP' => [2500, 'gbp'],      // rate 1
            'PKR' => [700000, 'pkr'],    // 7,000.00
            'JPY' => [3750, 'jpy'],      // zero-decimal: 3,750 yen
            'UGX' => [9250000, 'ugx'],   // 92,500 UGX, sent ×100
        ];

        foreach ($cases as $code => [$amount, $stripeCode]) {
            if ($code !== 'GBP') {
                $this->connect($code, 'acct_' . strtolower($code), ['chargesEnabled' => true, 'cardPayments' => 'active', 'linkPayments' => 'active']);
                $this->stripeSettingsFor($code, ['transaction_type' => 'authorize_capture', 'payment_methods' => ['card' => true]]);
            }
            $sessionId = 'cs_test_' . strtolower($code);
            $this->stripeApi->on('POST', '/v1/checkout/sessions', ['id' => $sessionId, 'object' => 'checkout.session', 'client_secret' => $sessionId . '_secret', 'expires_at' => time() + 86400]);
            $currencyId = (int) DB::table('currencies')->where('code', $code)->value('id');

            $this->createSession(['amount' => $amount, 'currency' => $code, 'stripeCurrency' => $code], $currencyId)
                ->assertOk()->assertJsonPath('data.sessionId', $sessionId);

            $calls = array_keys(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === 'POST' && $r['path'] === '/v1/checkout/sessions'));
            $index = end($calls);
            $params = $this->stripeApi->requests[$index]['params'];
            $this->assertSame($stripeCode, $params['line_items'][0]['price_data']['currency'], $code);
            $this->assertSame($amount, (int) $params['line_items'][0]['price_data']['unit_amount'], $code);
            $this->assertSame('acct_' . strtolower($code === 'GBP' ? 'gb' : $code), $this->stripeApi->stripeAccountHeaderFor($index), $code);
            $this->assertSame([$code, $amount], [
                DB::table('stripe_checkout_sessions')->where('stripe_session_id', $sessionId)->value('currency'),
                (int) DB::table('stripe_checkout_sessions')->where('stripe_session_id', $sessionId)->value('amount'),
            ], $code);
        }
    }

    public function test_display_only_currency_is_charged_in_the_default_currency_and_never_as_itself(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->connect('USD', 'acct_usd', ['chargesEnabled' => true, 'cardPayments' => 'active']);
        $this->stripeSettingsFor('USD', ['transaction_type' => 'authorize_capture', 'payment_methods' => ['card' => true]]);
        $pkr = DB::table('currencies')->insertGetId(['is_transactional' => false] + $this->currencyRow('PKR', 280, 2));
        $this->stripeApi->on('POST', '/v1/checkout/sessions', ['id' => 'cs_test_usd', 'object' => 'checkout.session', 'client_secret' => 'cs_test_usd_secret', 'expires_at' => time() + 86400]);

        // Asking Stripe to charge the display-only currency is refused before Stripe is called.
        $this->createSession(['currency' => 'PKR', 'stripeCurrency' => 'PKR'], $pkr)
            ->assertStatus(422)->assertJsonPath('chargeCurrency', 'USD');
        $this->assertNull($this->stripeRequestTo('POST', '/v1/checkout/sessions', required: false));

        // Shopping in PKR is charged in USD on the USD account.
        $this->createSession(['currency' => 'USD', 'stripeCurrency' => 'USD'], $pkr)->assertOk();
        [$index, $request] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertSame(['usd', 2500], [$request['params']['line_items'][0]['price_data']['currency'], (int) $request['params']['line_items'][0]['price_data']['unit_amount']]);
        $this->assertSame('acct_usd', $this->stripeApi->stripeAccountHeaderFor($index));
    }

    public function test_connect_mode_never_falls_back_to_the_platform_and_missing_credentials_fail_cleanly(): void
    {
        // Connect enabled, only GBP connected: a USD session has no account.
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $response = $this->createSession(['currency' => 'USD', 'stripeCurrency' => 'USD'], $this->usdId);
        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertNull($this->stripeRequestTo('POST', '/v1/checkout/sessions', required: false));

        // The platform secret for the environment is missing.
        config(['services.stripe.connect.sandbox.secret' => null]);
        $response = $this->createSession();
        $this->assertGreaterThanOrEqual(400, $response->status());
        $this->assertNull($this->stripeRequestTo('POST', '/v1/checkout/sessions', required: false));
        $this->assertStringNotContainsString('sk_test', $response->getContent());
        $this->assertSame(0, DB::table('stripe_checkout_sessions')->count());
    }

    private function sessionStatus(string $sessionId = 'cs_test_1', ?string $session = 'guest-session-from-test', string $query = '')
    {
        return $this->getJson('/api/web/checkout/stripe-session/' . $sessionId . $query, array_filter([
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => $session,
        ], fn ($value) => $value !== null));
    }

    private function currencyRow(string $code, float $rate, int $decimals): array
    {
        return [
            'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $code,
            'exchange_rate' => $rate, 'decimal_places' => $decimals, 'enabled' => true,
            'is_default' => false, 'is_transactional' => true,
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    public function test_card_payment_carries_the_order_summary_and_is_described_by_its_order_number(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->shippingCharge(5.0);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_gb', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        $this->placeOrder([
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 2]],
            'amount' => 5500,
            'phone' => '2102102100',
        ])->assertOk()->assertJsonPath('status', true);

        // Created with the itemized summary from the backend calculation.
        [$createIndex, $create] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($createIndex));
        $params = $create['params'];
        $this->assertSame(5500, (int) $params['amount']);
        $this->assertSame([['product_name' => 'Widget', 'quantity' => 2, 'unit_cost' => 2500]], $params['amount_details']['line_items']);
        $this->assertSame('500', (string) $params['amount_details']['shipping']['amount']);
        $this->assertSame('N1', $params['amount_details']['shipping']['to_postal_code']);
        $this->assertArrayNotHasKey('discount_amount', $params['amount_details']);
        $this->assertContains($params['amount_details']['enforce_arithmetic_validation'], ['false', false]);
        $this->assertSame('Ada Lovelace', $params['shipping']['name']);
        $this->assertSame('2102102100', $params['shipping']['phone']);
        $this->assertSame('1 Test Street', $params['shipping']['address']['line1']);
        $this->assertSame('GB', $params['shipping']['address']['country']);
        // A direct PaymentIntent (no Checkout Session): its own metadata.
        $this->assertSame(['store_id' => (string) self::STORE_ID, 'currency' => 'GBP'], $params['metadata']);
        $this->assertArrayNotHasKey('description', $params, 'The number does not exist before payment.');
        $this->assertArrayNotHasKey('receipt_email', $params);

        // Once numbered: "Order # 1001 for <billing email>", on the same account.
        [$updateIndex, $update] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($updateIndex));
        $orderNumber = (string) DB::table('orders')->value('order_number');
        $this->assertSame('1001', $orderNumber);
        $this->assertSame('Order # 1001 for ada@example.test', $update['params']['description']);
        // The order's number and customer are added (Stripe merges them with
        // store_id and currency); no description, products or contact details.
        $this->assertSame(
            ['order_number' => '1001', 'customer_id' => (string) DB::table('orders')->value('customer_id')],
            $update['params']['metadata']
        );
        // Receipts are off for this store: no receipt email either.
        $this->assertArrayNotHasKey('receipt_email', $update['params']);
    }

    public function test_rounded_unit_prices_are_itemized_exactly_as_charged(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        // A price below the currency's precision: charged and itemized as 0.33 each.
        DB::table('products')->where('id', $this->productId)->update(['price' => 0.333]);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_gb', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        $this->placeOrder([
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 3]],
            'amount' => 100,
        ])->assertOk()->assertJsonPath('status', true);

        [, $create] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $lines = $create['params']['amount_details']['line_items'];
        $this->assertSame([['product_name' => 'Widget', 'quantity' => 3, 'unit_cost' => 33]], $lines);
        // The summary is exactly what was charged (never a fabricated amount).
        $this->assertSame((int) $create['params']['amount'], $lines[0]['quantity'] * $lines[0]['unit_cost']);
        $this->assertSame('Ada Lovelace', $create['params']['shipping']['name']);
        [, $update] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb');
        $this->assertSame('Order # 1001 for ada@example.test', $update['params']['description']);
    }

    public function test_registered_shopper_always_pays_with_their_one_customer_described_by_their_account(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        // Saved cards on, a Customer per payment attempt off (the default).
        $this->stripeSettingsFor('GBP', ['saved_cards_enabled' => true]);
        $gbp = ['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]];
        $customerId = $this->customerWithUser('grace@example.test');
        DB::table('users')->where('email', 'grace@example.test')->update(['phone_number' => '5550100']);
        $this->actingAs(User::where('email', 'grace@example.test')->firstOrFail(), 'sanctum');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/customers', ['id' => 'cus_grace', 'object' => 'customer', 'metadata' => ['purpose' => 'saved_cards']])
            ->on('POST', '/v1/customers/cus_grace', ['id' => 'cus_grace', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_ok', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_ok', $this->intent('pi_ok', 'requires_capture', 'gbp'));

        // Not saving a card: the payment still belongs to their own Customer
        // (created once), described by their ACCOUNT, not this order's names.
        $this->placeOrder($gbp + ['email' => 'grace@example.test', 'firstName' => 'Someone', 'lastName' => 'Else'], 'grace-1')->assertOk();
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/customers'));
        [, $first] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_grace', $first['params']['customer']);
        $this->assertArrayNotHasKey('setup_future_usage', $first['params']);
        $this->assertSame(['store_id' => (string) self::STORE_ID, 'currency' => 'GBP', 'customer_id' => (string) $customerId], $first['params']['metadata']);
        $this->assertSame(1, DB::table('stripe_customers')->count());

        // Saving a card: the same Customer, never a second one.
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_held', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_held', $this->intent('pi_held', 'requires_capture', 'gbp'));
        $this->placeOrder($gbp + ['email' => 'grace@example.test', 'firstName' => 'Someone', 'lastName' => 'Else', 'savePaymentMethod' => true], 'grace-2')->assertOk();
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/customers'));
        [$detailsIndex, $details] = $this->stripeRequestTo('POST', '/v1/customers/cus_grace');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($detailsIndex));
        $this->assertSame(['email' => 'grace@example.test', 'name' => 'Grace Hopper', 'phone' => '5550100'], $details['params']);
        [, $second] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_grace', $second['params']['customer']);
        $this->assertSame(1, DB::table('stripe_customers')->count());

        // Later purchases reuse that Customer (never a new one) and keep its details current.
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('pi_once', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_once', $this->intent('pi_once', 'requires_capture', 'gbp'));
        $this->placeOrder($gbp + ['email' => 'grace@example.test', 'firstName' => 'Third', 'lastName' => 'Name'], 'grace-3')->assertOk();
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/customers'));
        [, $third] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_grace', $third['params']['customer']);
        [, $refreshed] = $this->stripeRequestTo('POST', '/v1/customers/cus_grace');
        $this->assertSame('Grace Hopper', $refreshed['params']['name']);

        // The order is described by its number and billing email; no
        // internal customer ID or other order metadata reaches Stripe.
        [, $update] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_once');
        $orderNumber = (string) DB::table('orders')->orderByDesc('id')->value('order_number');
        $this->assertSame('Order # ' . $orderNumber . ' for grace@example.test', $update['params']['description']);
        $this->assertSame(['order_number' => $orderNumber, 'customer_id' => (string) $customerId], $update['params']['metadata']);
        $this->assertSame((string) $customerId, $third['params']['metadata']['customer_id']);
    }

    /**
     * A guest's direct PaymentIntent belongs to a Stripe Customer: one per
     * checkout email on the charging account, created once (email stored
     * lowercase) and reused by that email's later guest checkouts. A
     * Customer that is not this store's guest Customer (another store's, a
     * signed-in shopper's saved-cards Customer) is never reused.
     */
    public function test_guest_direct_payment_belongs_to_one_reusable_customer_per_email(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $list = fn (array $customers) => ['object' => 'list', 'url' => '/v1/customers', 'has_more' => false, 'data' => $customers];
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('GET', '/v1/customers', $list([
                ['id' => 'cus_other_store', 'object' => 'customer', 'email' => 'guest.buyer@example.test', 'metadata' => ['purpose' => 'guest_checkout', 'store_id' => '99']],
                ['id' => 'cus_saved_cards', 'object' => 'customer', 'email' => 'guest.buyer@example.test', 'metadata' => ['purpose' => 'saved_cards', 'store_id' => (string) self::STORE_ID, 'user_id' => '5']],
            ]))
            ->on('POST', '/v1/customers', ['id' => 'cus_guest', 'object' => 'customer', 'email' => 'guest.buyer@example.test'])
            ->on('POST', '/v1/customers/cus_guest', ['id' => 'cus_guest', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_gb', $this->intent('pi_gb', 'requires_capture', 'gbp'));
        $guest = ['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1], 'firstName' => 'Guest', 'lastName' => 'Buyer', 'phone' => '2102102100'];

        $this->placeOrder($guest + ['email' => 'Guest.Buyer@Example.test'], 'guest-1')->assertOk();

        [$lookupIndex, $lookup] = $this->stripeRequestTo('GET', '/v1/customers');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($lookupIndex));
        $this->assertSame('guest.buyer@example.test', $lookup['params']['email']);
        [$createIndex, $create] = $this->stripeRequestTo('POST', '/v1/customers');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($createIndex));
        $this->assertSame('guest.buyer@example.test', $create['params']['email']);
        $this->assertSame(['store_id' => (string) self::STORE_ID, 'purpose' => 'guest_checkout'], $create['params']['metadata']);
        [, $details] = $this->stripeRequestTo('POST', '/v1/customers/cus_guest');
        $this->assertSame(['name' => 'Guest Buyer', 'phone' => '2102102100'], $details['params']);
        [, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_guest', $intent['params']['customer']);
        $this->assertArrayNotHasKey('setup_future_usage', $intent['params']);
        $this->assertSame(0, DB::table('stripe_customers')->count(), 'A guest Customer is never linked to a shopper.');

        // The same email again: the Customer is found and reused, not created.
        $this->stripeApi
            ->on('GET', '/v1/customers', $list([['id' => 'cus_guest', 'object' => 'customer', 'email' => 'guest.buyer@example.test', 'metadata' => ['purpose' => 'guest_checkout', 'store_id' => (string) self::STORE_ID]]]))
            ->on('POST', '/v1/payment_intents', $this->intent('pi_again', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_again', $this->intent('pi_again', 'requires_capture', 'gbp'));
        $this->placeOrder($guest + ['email' => 'guest.buyer@example.test'], 'guest-2')->assertOk();
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/customers'));
        [, $again] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_guest', $again['params']['customer']);
    }

    /** Stripe failing to give a guest Customer never blocks the payment: it proceeds without one. */
    public function test_guest_direct_payment_proceeds_without_a_customer_when_stripe_cannot_provide_one(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('GET', '/v1/customers', ['error' => ['type' => 'api_error', 'message' => 'Unavailable']], 500)
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertOk()->assertJsonPath('status', true);

        [, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertArrayNotHasKey('customer', $intent['params']);
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/customers'));
        $this->assertSame(1, DB::table('orders')->count());
    }

    /**
     * A discounted Checkout Session keeps every product and the shipping as
     * their own lines; the discount is a single-use coupon of that amount on
     * the session's own account. When Stripe refuses the coupon, the order
     * is one line (the amount is always the quoted one).
     */
    public function test_discounted_checkout_session_keeps_its_lines_with_the_discount_as_a_coupon(): void
    {
        $this->sessionStore();
        \Stripe\Stripe::setApiKey(config('services.stripe.connect.sandbox.secret'));
        $lines = \App\Services\StripeOrderSummary::lines([
            ['name' => 'Widget', 'quantity' => 2, 'convertedPrice' => 25.0, 'lineTotal' => 50.0],
        ], 5.0, 10.0, 4500, \App\Models\Currency::findOrFail($this->gbpId));
        $quote = fn () => [
            'storeId' => self::STORE_ID, 'amount' => 4500, 'currency' => 'GBP', 'captureMethod' => 'automatic',
            'paymentMethodTypes' => ['card'], 'paymentMethodConfigurationId' => null, 'adaptivePricing' => true,
            'statementDescriptor' => null, 'createCustomer' => false, 'stripeOptions' => ['stripe_account' => 'acct_gb'],
            'livemode' => false, 'productName' => 'Order from Test store', 'returnUrl' => 'https://shop.example.test/checkout/complete',
            'lineItems' => \App\Services\StripeOrderSummary::checkoutSessionLineItems($lines, 'GBP'),
            'discountAmount' => \App\Services\StripeOrderSummary::checkoutSessionDiscount($lines),
        ];
        $this->stripeApi->on('POST', '/v1/coupons', ['id' => 'coupon_order', 'object' => 'coupon', 'amount_off' => 1000, 'currency' => 'gbp']);

        app(\App\Services\StripeCheckoutSessionService::class)->create($quote(), [], null, null);

        [$couponIndex, $coupon] = $this->stripeRequestTo('POST', '/v1/coupons');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($couponIndex));
        $this->assertSame(['1000', 'gbp', 'once', '1'], [(string) $coupon['params']['amount_off'], $coupon['params']['currency'], $coupon['params']['duration'], (string) $coupon['params']['max_redemptions']]);
        [, $session] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $params = $session['params'];
        $this->assertSame(['Widget', 'Shipping'], array_map(fn ($l) => $l['price_data']['product_data']['name'], $params['line_items']));
        $this->assertSame(['2500', '500'], array_map(fn ($l) => (string) $l['price_data']['unit_amount'], $params['line_items']));
        $this->assertSame(['2', '1'], array_map(fn ($l) => (string) $l['quantity'], $params['line_items']));
        $this->assertSame([['coupon' => 'coupon_order']], $params['discounts']);
        $this->assertSame('true', (string) $params['adaptive_pricing']['enabled']);
        $this->assertSame(['storeId', 'pendingCheckoutId'], array_keys($params['metadata']));

        // Stripe refuses the coupon: one order line, no discount.
        $this->stripeApi->requests = [];
        $this->stripeApi->on('POST', '/v1/coupons', ['error' => ['type' => 'api_error', 'message' => 'Unavailable']], 500)
            ->on('POST', '/v1/checkout/sessions', ['id' => 'cs_test_2', 'object' => 'checkout.session', 'client_secret' => 'cs_test_2_secret', 'expires_at' => time() + 86400]);
        app(\App\Services\StripeCheckoutSessionService::class)->create($quote(), [], null, null);
        [, $fallback] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertSame([['Order from Test store', '4500', '1']], array_map(fn ($l) => [$l['price_data']['product_data']['name'], (string) $l['price_data']['unit_amount'], (string) $l['quantity']], $fallback['params']['line_items']));
        $this->assertArrayNotHasKey('discounts', $fallback['params']);
    }

    public function test_guest_attempt_customer_is_described_by_the_checkout_details(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb');
        $this->stripeSettingsFor('GBP', ['create_customer_on_payment_attempt' => true]);
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/customers', ['id' => 'cus_attempt', 'object' => 'customer'])
            ->on('POST', '/v1/customers/cus_attempt', ['id' => 'cus_attempt', 'object' => 'customer'])
            ->on('POST', '/v1/payment_intents', $this->intent('pi_gb', 'requires_capture', 'gbp'))
            ->on('POST', '/v1/payment_intents/pi_gb', $this->intent('pi_gb', 'requires_capture', 'gbp'));

        $this->placeOrder([
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1],
            'email' => 'guest.buyer@example.test', 'firstName' => 'Guest', 'lastName' => 'Buyer', 'phone' => '2102102100',
        ])->assertOk();

        [$createIndex, $create] = $this->stripeRequestTo('POST', '/v1/customers');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($createIndex));
        $this->assertSame('guest', $create['params']['metadata']['customerType']);
        [, $details] = $this->stripeRequestTo('POST', '/v1/customers/cus_attempt');
        $this->assertSame(['email' => 'guest.buyer@example.test', 'name' => 'Guest Buyer', 'phone' => '2102102100'], $details['params']);
        [, $intent] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('cus_attempt', $intent['params']['customer']);
        $this->assertSame(0, DB::table('stripe_customers')->count(), 'A guest Customer is never stored for reuse.');
    }

    public function test_checkout_session_lists_products_and_shipping_as_separate_lines(): void
    {
        $this->sessionStore();
        $this->shippingCharge(5.0);

        $this->createSession(['amount' => 3000])->assertOk()->assertJsonPath('status', true);

        [$index, $request] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $lines = $request['params']['line_items'];
        $this->assertSame(['Widget', 'Shipping'], array_map(fn ($l) => $l['price_data']['product_data']['name'], $lines));
        $this->assertSame(['2500', '500'], array_map(fn ($l) => (string) $l['price_data']['unit_amount'], $lines));
        $this->assertSame(['1', '1'], array_map(fn ($l) => (string) $l['quantity'], $lines));
        $this->assertSame('gbp', $lines[0]['price_data']['currency']);
        $this->assertSame(['storeId', 'pendingCheckoutId'], array_keys($request['params']['metadata']));
        $this->assertSame(3000, (int) DB::table('stripe_checkout_sessions')->value('amount'));
    }

    public function test_checkout_session_completed_by_webhook_is_described_by_its_order_number(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();
        $this->paidSessionRoutes();

        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject())->assertOk();

        $this->assertSame(1, DB::table('orders')->count());
        [$index, $update] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame('Order # 1001 for ada@example.test', $update['params']['description']);
        $this->assertArrayNotHasKey('metadata', $update['params']);

        // Redelivery changes nothing and describes no other order.
        $updates = $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb');
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_cs_1')->assertOk();
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame($updates, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb'));
    }

    /**
     * BigCommerce-style details on a Checkout Session payment: the
     * checkout's own shipping address on the PaymentIntent (billing stays
     * what the shopper enters in the Payment Element), and once the order
     * exists "Order # <number> for <billing email>" as the PaymentIntent's
     * description. No order or customer metadata is added to the
     * PaymentIntent or the session, nothing is written to a Stripe Customer,
     * and the required metadata is never removed.
     */
    public function test_checkout_session_payment_carries_its_shipping_and_order_details(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession(['billingSame' => false, 'phone' => '+44 20 1234 5678', 'addressLine2' => 'Flat 2'])->assertOk();

        [, $create] = $this->stripeRequestTo('POST', '/v1/checkout/sessions');
        $intentData = $create['params']['payment_intent_data'];
        $this->assertSame([
            'name' => 'Ada Lovelace',
            'phone' => '+44 20 1234 5678',
            'address' => ['line1' => '1 Test Street', 'line2' => 'Flat 2', 'city' => 'London', 'state' => 'LDN', 'postal_code' => 'N1', 'country' => 'GB'],
        ], $intentData['shipping']);
        // No order yet: no description, order_id or invented identifiers.
        $this->assertArrayNotHasKey('description', $intentData);
        $this->assertSame(['storeId', 'pendingCheckoutId'], array_keys($create['params']['metadata']));
        // Receipts only when the store sends them (off here).
        $this->assertArrayNotHasKey('receipt_email', $intentData);
        $this->assertArrayNotHasKey('customer', $create['params']);

        $this->paidSessionRoutes();
        $this->stripeApi->on('POST', '/v1/checkout/sessions/cs_test_1', $this->sessionObject());
        $orderNumber = $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])
            ->assertOk()->json('orderNumber');
        $this->assertSame('1001', (string) $orderNumber);
        [$intentIndex, $intentUpdate] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($intentIndex));
        $this->assertSame('Order # 1001 for ada@example.test', $intentUpdate['params']['description']);
        $this->assertArrayNotHasKey('metadata', $intentUpdate['params']);

        // The session is not updated: its storeId and pendingCheckoutId
        // (webhook and recovery) stay as created.
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/checkout/sessions/cs_test_1'));

        // No Stripe Customer was created or overwritten with this order's details.
        $this->assertSame([], array_filter($this->stripeApi->requests, fn ($r) => str_starts_with($r['path'], '/v1/customers')));

        // Retries and webhook redelivery describe nothing again.
        $this->placeOrder(['paymentMethodId' => '', 'checkoutSessionId' => 'cs_test_1'])->assertOk()->assertJsonPath('orderNumber', $orderNumber);
        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject(), 'evt_cs_retry')->assertOk();
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_gb'));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/checkout/sessions/cs_test_1'));
        $this->assertSame(1, DB::table('orders')->count());
    }

    /** Describing the payment is best effort: Stripe refusing it never fails the order. */
    public function test_a_failed_description_update_never_fails_the_order(): void
    {
        $this->sessionStore(['transaction_type' => 'authorize_capture']);
        $this->createSession()->assertOk();
        $this->paidSessionRoutes();
        $this->stripeApi->on('POST', '/v1/payment_intents/pi_gb', ['error' => ['type' => 'api_error', 'message' => 'Unavailable']], 500);

        $this->signedConnectWebhook('checkout.session.completed', $this->sessionObject())->assertOk();

        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame('completed', DB::table('stripe_checkout_sessions')->value('status'));
        $this->assertSame('Order # 1001 for ada@example.test', $this->stripeRequestTo('POST', '/v1/payment_intents/pi_gb')[1]['params']['description']);
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/checkout/sessions/cs_test_1'));
    }

    /**
     * Each checkout carries its own customer and address: a registered
     * shopper's sessions name their tenant customer (never users.id or a
     * Stripe Customer) and each order's own shipping address; another
     * shopper's session never gets theirs. No customer IDs are sent, and the
     * receipt email is set only once the order exists.
     */
    public function test_each_checkout_session_carries_its_own_customer_and_address(): void
    {
        $this->sessionStore(['send_receipt_email' => true]);
        $customerId = $this->customerWithUser('grace@example.test');
        // Make users.id differ from customers.id so a mix-up would show.
        DB::table('users')->where('email', 'grace@example.test')->update(['id' => $customerId + 100]);
        $this->actingAs(User::where('email', 'grace@example.test')->firstOrFail(), 'sanctum');

        $sessions = [];
        $create = function (string $sessionId, array $overrides) use (&$sessions) {
            $this->stripeApi->on('POST', '/v1/checkout/sessions', [
                'id' => $sessionId, 'object' => 'checkout.session', 'client_secret' => $sessionId . '_secret', 'expires_at' => time() + 86400,
            ]);
            $this->createSession($overrides)->assertOk()->assertJsonPath('data.sessionId', $sessionId);
            $sessions[$sessionId] = $this->stripeRequestTo('POST', '/v1/checkout/sessions')[1]['params'];
        };

        $create('cs_grace_1', ['firstName' => 'Grace', 'lastName' => 'Hopper', 'email' => 'grace@example.test', 'addressLine1' => '1 Navy Yard', 'zip' => 'E1', 'billingSame' => false]);
        $create('cs_grace_2', ['firstName' => 'Grace', 'lastName' => 'Hopper', 'email' => 'grace@example.test', 'addressLine1' => '9 Harbour Road', 'zip' => 'SW1', 'billingSame' => true]);
        $this->app['auth']->forgetGuards();
        $create('cs_alan', ['firstName' => 'Alan', 'lastName' => 'Turing', 'email' => 'alan@example.test', 'addressLine1' => '2 Bletchley Park', 'zip' => 'MK3']);

        foreach (['cs_grace_1', 'cs_grace_2'] as $sessionId) {
            $this->assertSame(['storeId', 'pendingCheckoutId'], array_keys($sessions[$sessionId]['metadata']));
            $this->assertArrayNotHasKey('receipt_email', $sessions[$sessionId]['payment_intent_data']);
            $this->assertSame('Grace Hopper', $sessions[$sessionId]['payment_intent_data']['shipping']['name']);
        }
        $this->assertSame(['1 Navy Yard', 'E1'], [$sessions['cs_grace_1']['payment_intent_data']['shipping']['address']['line1'], $sessions['cs_grace_1']['payment_intent_data']['shipping']['address']['postal_code']]);
        $this->assertSame(['9 Harbour Road', 'SW1'], [$sessions['cs_grace_2']['payment_intent_data']['shipping']['address']['line1'], $sessions['cs_grace_2']['payment_intent_data']['shipping']['address']['postal_code']]);

        // The guest: their own details and no customer ID.
        $this->assertSame(['storeId', 'pendingCheckoutId'], array_keys($sessions['cs_alan']['metadata']));
        $this->assertArrayNotHasKey('receipt_email', $sessions['cs_alan']['payment_intent_data']);
        $this->assertSame('Alan Turing', $sessions['cs_alan']['payment_intent_data']['shipping']['name']);
        $this->assertSame('2 Bletchley Park', $sessions['cs_alan']['payment_intent_data']['shipping']['address']['line1']);

        // No shared Stripe Customer was written with any order's details.
        $this->assertSame([], array_filter($this->stripeApi->requests, fn ($r) => str_starts_with($r['path'], '/v1/customers')));
    }

    private function shippingCharge(float $charge): void
    {
        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldReceive('withinQuote')->andReturnUsing(fn (callable $work) => $work());
        $shipping->shouldReceive('getCheckoutShippingRates')->andReturn(['success' => true, 'rates' => [[
            'method_id' => 1, 'service_type' => 'GROUND', 'display_name' => 'Ground', 'total_charge' => $charge,
        ]]]);
        $this->app->instance(ShippingRateService::class, $shipping);
    }

    public function test_checkout_session_ui_mode_matches_the_installed_stripe_api_version(): void
    {
        $session = \Stripe\Checkout\Session::class;
        $expected = defined($session . '::UI_MODE_ELEMENTS') ? 'elements' : 'custom';

        $this->assertSame($expected, \App\Services\StripeCheckoutSessionService::elementsUiMode());
        // Never a value the pinned API version would reject.
        $this->assertTrue(
            in_array(\App\Services\StripeCheckoutSessionService::elementsUiMode(), array_filter(
                (new \ReflectionClass($session))->getConstants(),
                fn ($value, $name) => str_starts_with($name, 'UI_MODE_'),
                ARRAY_FILTER_USE_BOTH
            ), true)
        );
    }

    public function test_a_session_stripe_rejects_is_a_controlled_500_with_a_reference_not_a_502(): void
    {
        $this->sessionStore();
        $this->stripeApi->on('POST', '/v1/checkout/sessions', ['error' => [
            'type' => 'invalid_request_error', 'code' => 'parameter_invalid_enum', 'param' => 'ui_mode',
            'message' => 'Invalid ui_mode: must be one of hosted, embedded, or custom',
        ]], 400, ['Request-Id' => 'req_probe_1']);
        \Illuminate\Support\Facades\Log::spy();

        $response = $this->createSession()->assertStatus(500)
            ->assertJsonPath('status', false)
            ->assertJsonPath('reason', 'checkout_session_failed')
            ->assertJsonPath('retryable', false)
            ->assertJsonPath('stripeErrorCode', 'parameter_invalid_enum');
        $referenceId = $response->json('referenceId');
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $referenceId);
        $this->assertStringContainsString($referenceId, (string) $response->json('message'));

        // Logged with the same reference and Stripe's details.
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->withArgs(
            fn ($message, $context) => $message === 'Stripe Checkout Session could not be created.'
                && $context['reference_id'] === $referenceId
                && $context['stripe_error_param'] === 'ui_mode'
                && $context['stripe_http_status'] === 400
                && $context['stripe_account_id'] === 'acct_gb'
        )->once();

        // No pending checkout, order, payment or stock change is left behind.
        $this->assertSame(0, DB::table('stripe_checkout_sessions')->count());
        $this->assertSame([0, 0, 10], [DB::table('orders')->count(), DB::table('payments')->count(), (int) DB::table('products')->value('current_stock')]);
    }

    public function test_a_stripe_outage_while_creating_a_session_is_a_retryable_503(): void
    {
        $this->sessionStore();
        $this->stripeApi->on('POST', '/v1/checkout/sessions', ['error' => [
            'type' => 'api_error', 'message' => 'An unknown error occurred.',
        ]], 500);

        $this->createSession()->assertStatus(503)
            ->assertJsonPath('status', false)
            ->assertJsonPath('reason', 'checkout_session_failed')
            ->assertJsonPath('retryable', true)
            ->assertJsonPath('message', 'The payment provider is temporarily unavailable. Please try again in a moment.');
        $this->assertSame(0, DB::table('stripe_checkout_sessions')->count());

        // The same request succeeds once Stripe answers again.
        $this->stripeApi->on('POST', '/v1/checkout/sessions', [
            'id' => 'cs_test_1', 'object' => 'checkout.session', 'client_secret' => 'cs_test_1_secret_abc', 'expires_at' => time() + 86400,
        ]);
        $this->createSession()->assertOk()->assertJsonPath('data.sessionId', 'cs_test_1');
        $this->assertSame(1, DB::table('stripe_checkout_sessions')->count());
    }

    private function sessionStore(array $configuration = []): void
    {
        $this->enableDynamicMode();
        config(['services.stripe.connect.webhook_secret' => 'whsec_test_connect']);
        DB::connection('central')->table('stores')->where('id', 1)->update(['base_url' => 'https://shop.example.test']);
        $this->connect('GBP', 'acct_gb', status: ['chargesEnabled' => true, 'cardPayments' => 'active', 'linkPayments' => 'active']);
        $this->stripeSettingsFor('GBP', array_replace([
            'stripe_link_enabled' => true,
            'payment_methods' => ['card' => true, 'link' => true],
        ], $configuration));
        $this->stripeApi->on('POST', '/v1/checkout/sessions', [
            'id' => 'cs_test_1', 'object' => 'checkout.session', 'client_secret' => 'cs_test_1_secret_abc', 'expires_at' => time() + 86400,
        ]);
    }

    private function sessionPayload(array $overrides = [], ?int $currencyId = null): array
    {
        return array_replace([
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
            'selectedCurrency' => ['id' => $currencyId ?? $this->gbpId, 'exchangeRate' => 1],
            'currency' => 'GBP',
            'stripeCurrency' => 'GBP',
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], $overrides);
    }

    private function createSession(array $overrides = [], ?int $currencyId = null)
    {
        return $this->postJson('/api/web/checkout/stripe-session', $this->sessionPayload($overrides, $currencyId), [
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
        ]);
    }

    private function sessionObject(array $overrides = []): array
    {
        return array_replace([
            'id' => 'cs_test_1', 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'paid',
            'amount_total' => 2500, 'currency' => 'gbp', 'payment_intent' => 'pi_gb', 'livemode' => false,
            'metadata' => ['storeId' => (string) self::STORE_ID, 'pendingCheckoutId' => (string) DB::table('stripe_checkout_sessions')->where('stripe_session_id', 'cs_test_1')->value('reference')],
            'presentment_details' => ['presentment_amount' => 3100, 'presentment_currency' => 'usd'],
        ], $overrides);
    }

    private function paidSessionRoutes(array $sessionOverrides = [], string $intentStatus = 'succeeded'): void
    {
        $this->stripeApi
            ->on('GET', '/v1/checkout/sessions/cs_test_1', $this->sessionObject($sessionOverrides))
            ->on('GET', '/v1/payment_intents/pi_gb', $this->intent('pi_gb', $intentStatus, 'gbp'))
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents/pi_gb', $this->intent('pi_gb', $intentStatus, 'gbp'));
    }

    private function signedConnectWebhook(string $type, array $session, string $eventId = 'evt_cs_1')
    {
        $payload = json_encode([
            'id' => $eventId, 'object' => 'event', 'type' => $type, 'account' => 'acct_gb', 'livemode' => false,
            'data' => ['object' => $session],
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

    private function headerOf(array $request, string $name): ?string
    {
        foreach ($request['headers'] as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }

    private function stripeSettingsFor(string $currency, array $configuration): void
    {
        $connection = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency($currency)->firstOrFail();
        $connection->update(['configuration' => array_replace($connection->configuration ?? [], $configuration)]);
    }

    /** @return array{0: int, 1: array}|null the last request to this route */
    private function stripeRequestTo(string $method, string $path, bool $required = true): ?array
    {
        $found = null;
        foreach ($this->stripeApi->requests as $i => $request) {
            if ($request['method'] === $method && $request['path'] === $path) {
                $found = [$i, $request];
            }
        }
        if ($required && $found === null) {
            $this->fail("No Stripe request {$method} {$path}.");
        }

        return $found;
    }

    private function offlinePayload(string $code, string $label, array $overrides = []): array
    {
        $payload = array_replace([
            'paymentMethod' => $label,
            'paymentMethodCode' => $code,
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
            'shippingCost' => 0,
            'method_id' => 1,
            'service_type' => 'GROUND',
            'destination' => ['country_code' => 'GB'],
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], $overrides);

        return $payload;
    }

    private function offlineMethod(string $code, string $label, array $configuration, bool $enabled = true): void
    {
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => $code, 'category' => 'offline',
            'display_name' => $label, 'is_enabled' => $enabled, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode($configuration),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function assertOfflineOrderRecorded(string $label): void
    {
        $order = DB::table('orders')->first();
        $this->assertNotNull($order, 'The offline order was not saved.');
        $this->assertSame('1001', (string) $order->order_number);
        $this->assertSame('guest-session-from-test', $order->session_id);
        // Only manual_payment creates an order awaiting fulfillment: offline orders await payment.
        $this->assertSame('Awaiting Payment', $order->status);
        $this->assertSame(0, (int) $order->is_draft);
        $billingAddress = json_decode((string) $order->billing_address, true);
        $this->assertSame('Ada Lovelace', $billingAddress['name']);
        $this->assertSame('ada@example.test', $billingAddress['email']);
        $this->assertSame('1 Test Street', $billingAddress['addressLine1']);
        $this->assertSame('London', $billingAddress['city']);
        $this->assertSame('LDN', $billingAddress['state']);
        $this->assertSame('N1', $billingAddress['zip']);
        $this->assertSame('GB', $billingAddress['country']);
        $this->assertSame(1, DB::table('order_items')->where('order_id', $order->id)->count());
        $this->assertSame(9, (int) DB::table('products')->value('current_stock'));
        $billing = DB::table('billing_information')->where('id', $order->billing_information_id)->first();
        $this->assertNotNull($billing);
        $this->assertSame($label, $billing->payment_method);
        $this->assertSame((int) $order->customer_id, (int) $billing->customer_id);
        $this->assertSame($billing->address_line_1, $billingAddress['addressLine1']);
        // No gateway transaction: nothing for Stripe capture/refund/webhooks.
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame([], $this->stripeApi->requests, 'An offline order must not call Stripe.');
    }

    private function placeOrder(array $overrides = [], string $idempotencyKey = 'checkout-attempt-1', array $headers = [])
    {
        return $this->postJson('/api/web/orders/place-order', array_replace([
            'paymentMethodId' => 'pm_card',
            'paymentMethod' => 'card',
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
            'shippingCost' => 0,
            'method_id' => 1,
            'service_type' => 'GROUND',
            'destination' => ['country_code' => 'GB'],
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], $overrides), array_replace([
            'X-Store-Hash' => self::STORE_HASH,
            'X-Session-ID' => 'guest-session-from-test',
            'Idempotency-Key' => $idempotencyKey,
        ], $headers));
    }

    private function dashboard(string $action, array $payload)
    {
        $request = Request::create('/api/dashboard/orders', 'POST', $payload);
        $request->headers->set('Idempotency-Key', 'dashboard-attempt-1');
        $request->headers->set('X-Session-ID', 'unrelated-dashboard-session');
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return app(OrderController::class)->{$action}($request);
    }

    private function existingCustomerPayload(int $customerId, array $overrides = []): array
    {
        return array_replace([
            'customerId' => $customerId,
            'amount' => 2500,
            'selectedCurrency' => ['id' => $this->usdId],
            'paymentMethod' => ['method' => 'credit_card', 'paymentMethodId' => 'pm_card'],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'billingInformation' => [
                'firstName' => 'Grace', 'lastName' => 'Hopper', 'email' => 'existing@example.test',
                'addressLine1' => '2 Test Road', 'city' => 'London', 'state' => 'LDN', 'zip' => 'N2', 'country' => 'GB',
            ],
        ], $overrides);
    }

    private function newCustomerPayload(array $overrides = []): array
    {
        return array_replace([
            'email' => 'new.customer@example.test',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'firstName' => 'Alan',
            'lastName' => 'Turing',
            'amount' => 2500,
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'paymentMethod' => ['method' => 'credit_card', 'paymentMethodId' => 'pm_card'],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'billingInformation' => [
                'firstName' => 'Alan', 'lastName' => 'Turing', 'addressLine1' => '3 Test Lane',
                'city' => 'London', 'state' => 'LDN', 'zip' => 'N3', 'country' => 'GB',
            ],
        ], $overrides);
    }

    private function customerWithUser(string $email): int
    {
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => $email, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('users')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Grace Hopper',
            'email' => $email, 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::where('email', $email)->firstOrFail(), 'sanctum');

        return $customerId;
    }

    private function currency(string $code, bool $default = false, bool $transactional = true): int
    {
        return DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $code,
            'exchange_rate' => 1, 'decimal_places' => 2, 'enabled' => true,
            'is_default' => $default, 'is_transactional' => $transactional,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function enableDynamicMode(): void
    {
        config([
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => true,
        ]);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'stripe', 'category' => 'online',
            'display_name' => 'Stripe', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function connect(string $currency, string $accountId, ?array $status = ['chargesEnabled' => true, 'cardPayments' => 'active']): void
    {
        if ($status !== null) {
            $status['supportedCurrencies'] = [$currency];
        }
        \App\Models\StoreStripeCurrencyConnection::create([
            'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $accountId,
            'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
            'is_enabled' => true, 'is_configured' => true,
            'configuration' => ['transaction_type' => 'authorize_only', 'payment_methods' => ['card' => true]],
            'account_status' => $status,
            'credentials' => ['stripe_user_id' => $accountId, 'access_token' => 'tok_connected', 'livemode' => false],
        ]);
        DB::connection('central')->table('stripe_currency_accounts')->insert([
            // Central rows are keyed by stores.legacy_store_id, not stores.id.
            'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $accountId,
            'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function paymentMethod(string $id): array
    {
        return ['id' => $id, 'object' => 'payment_method', 'type' => 'card', 'billing_details' => ['name' => 'Ada Lovelace', 'address' => []]];
    }

    private function intent(string $id, string $status, string $currency = 'usd', string $paymentMethod = 'pm_card'): array
    {
        return [
            'id' => $id, 'object' => 'payment_intent', 'status' => $status, 'amount' => 2500,
            'currency' => $currency, 'payment_method' => $paymentMethod, 'livemode' => false,
            'client_secret' => $id . '_secret',
            'latest_charge' => in_array($status, ['requires_capture', 'succeeded'], true) ? 'ch_' . $id : null,
            'metadata' => ['store_id' => (string) self::STORE_ID],
        ];
    }
}
