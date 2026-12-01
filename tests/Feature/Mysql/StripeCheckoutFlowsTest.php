<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\User;
use App\Services\TenantCredentialResolver;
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
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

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
        foreach (['pi_ok', 'pi_gb', 'pi_3ds', 'pi_once', 'pi_held', 'pi_dash', 'pi_dash3ds', 'pi_server', 'pi_new3ds', 'pi_newok', 'pi_cap', 'pi_us'] as $intentId) {
            $this->stripeApi->on('GET', "/v1/charges/ch_{$intentId}", [
                'id' => "ch_{$intentId}", 'object' => 'charge',
                'outcome' => ['risk_level' => 'normal', 'risk_score' => 12],
            ]);
        }
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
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

        $this->assertSame('1001', $response->json('order_number'));
        foreach (array_keys($this->stripeApi->requests) as $i) {
            $this->assertNull($this->stripeApi->stripeAccountHeaderFor($i), 'Legacy mode must not send Stripe-Account.');
            $this->assertSame('Bearer sk_test_legacy_platform', $this->stripeApi->authorizationFor($i));
        }
        $payment = DB::table('payments')->first();
        $this->assertSame('pi_ok', $payment->stripe_session_id);
        $this->assertNull($payment->stripe_account_id);
        $this->assertSame('authorized', $payment->payment_status);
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
        $orderId = (int) DB::table('orders')->value('id');
        $refund = app(OrderController::class)->refund($orderId);

        $this->assertSame(200, $refund->status(), $refund->getContent());
        $this->assertSame('refunded', DB::table('payments')->value('payment_status'));
        $this->assertSame('/v1/refunds', $this->stripeApi->requests[0]['path']);
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor(0));
    }

    public function test_declined_card_leaves_no_order_customer_stock_change_or_number(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_methods/pm_card', $this->paymentMethod('pm_card'))
            ->on('POST', '/v1/payment_intents', ['error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'generic_decline',
                'message' => 'Your card was declined.',
            ]], 402);

        $response = $this->placeOrder()->assertStatus(500)->assertJsonPath('status', false)
            ->assertJsonPath('error', 'Your card was declined.')
            ->assertJsonPath('code', 'card_declined')
            ->assertJsonPath('decline_code', 'generic_decline');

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
            ->assertJsonPath('payment_intent_id', 'pi_3ds')
            ->assertJsonPath('payment_intent_client_secret', 'pi_3ds_secret')
            ->assertJsonPath('order_number', null);
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('customers')->count());
        $this->assertSame(10, (int) DB::table('products')->value('current_stock'));

        // Stripe.js handled the action; the intent now needs server confirmation.
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_3ds', $this->intent('pi_3ds', 'requires_confirmation'))
            ->on('POST', '/v1/payment_intents/pi_3ds/confirm', $this->intent('pi_3ds', 'requires_capture'));

        $this->placeOrder(['paymentIntentId' => 'pi_3ds'])->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('payment_intent_id', 'pi_3ds')
            ->assertJsonPath('order_number', '1001');
        $this->assertSame(1, DB::table('orders')->count());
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
            ->assertJsonPath('order_number', '1001');
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('payments')->count());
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

    public function test_dynamic_checkout_refuses_unverified_currency_accounts(): void
    {
        $this->enableDynamicMode();
        $this->connect('GBP', 'acct_gb', status: null);
        $this->placeOrder(['selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 1]])->assertStatus(422)
            ->assertJsonPath('message', 'The Stripe account connected for GBP has not been verified yet. Refresh its status in payment settings.');
        $this->assertSame([], $this->stripeApi->requests);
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
        $payment = DB::table('payments')->first();
        $this->assertSame('acct_gb', $payment->stripe_account_id);
        $this->assertSame('authorized', $payment->payment_status);
        foreach (array_keys($this->stripeApi->requests) as $i) {
            $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($i));
        }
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
        $this->assertNull($payment->stripe_account_id);
        $this->assertSame('authorized', $payment->payment_status);
        $this->assertNull($this->stripeApi->stripeAccountHeaderFor(1));
    }

    // ================================================================
    // Helpers
    // ================================================================

    private function placeOrder(array $overrides = [])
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
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], $overrides), [
            'X-Store-Hash' => self::STORE_HASH,
            'Idempotency-Key' => 'checkout-attempt-1',
        ]);
    }

    private function dashboard(string $action, array $payload)
    {
        $request = Request::create('/api/dashboard/orders', 'POST', $payload);
        $request->headers->set('Idempotency-Key', 'dashboard-attempt-1');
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
            'store_id' => 1, 'currency' => $currency, 'stripe_account_id' => $accountId,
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
