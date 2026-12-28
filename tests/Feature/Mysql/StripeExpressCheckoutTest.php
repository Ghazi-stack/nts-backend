<?php

namespace Tests\Feature\Mysql;

use App\Services\FedEx\ShippingRateService;
use App\Services\TenantCredentialResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\Stripe;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Express checkout PaymentIntents (finding 8): server pricing in the charge
 * currency, update-intent on the right account, and completion through
 * place-order with paymentIntentId. Stripe is faked; nothing leaves the
 * machine.
 *
 * @group mysql
 */
class StripeExpressCheckoutTest extends MysqlIntegrationTestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 4;

    private FakeStripeHttpClient $stripeApi;
    private int $gbpId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.connect.connect_enabled' => true,
            'services.stripe.connect.dynamic_settings_enabled' => true,
            'services.stripe.secret' => 'sk_test_legacy_platform',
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
        $shipping->shouldReceive('getCheckoutShippingRates')->andReturn(['success' => true, 'rates' => [[
            'method_id' => 1, 'service_type' => 'GROUND', 'display_name' => 'Ground', 'total_charge' => 4.0,
        ]]]);
        $this->app->instance(ShippingRateService::class, $shipping);

        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID,
            'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Default USD; GBP transactional at 1 USD = 0.8 GBP; PKR display-only.
        $this->currency('USD', 1, true);
        $this->gbpId = $this->currency('GBP', 0.8);
        $this->currency('PKR', 280, false, false);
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
        foreach (['GBP' => 'acct_gb', 'USD' => 'acct_us'] as $currency => $account) {
            \App\Models\StoreStripeCurrencyConnection::create([
                'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $account,
                'connection_type' => 'standard', 'livemode' => false, 'is_connected' => true,
                'is_enabled' => true, 'is_configured' => true,
                'configuration' => ['transaction_type' => 'authorize_only', 'payment_methods' => ['card' => true]],
                'account_status' => ['chargesEnabled' => true, 'cardPayments' => 'active', 'supportedCurrencies' => [$currency]],
                'credentials' => ['stripe_user_id' => $account, 'access_token' => 'tok_connected', 'livemode' => false],
            ]);
            DB::connection('central')->table('stripe_currency_accounts')->insert([
                'store_id' => self::STORE_ID, 'currency' => $currency, 'stripe_account_id' => $account,
                'connection_type' => 'standard', 'livemode' => false, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->stripeApi = new FakeStripeHttpClient();
        ApiRequestor::setHttpClient($this->stripeApi);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
    }

    public function test_create_intent_prices_in_the_charge_currency_on_its_account(): void
    {
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('requires_payment_method', 2400));

        // 25.00 USD * 0.8 = 20.00 GBP + 4.00 GBP shipping; the client's
        // shippingCost/discount are ignored.
        $this->express('create-intent', ['currency' => 'GBP', 'shippingCost' => 0, 'discountAmount' => 10])
            ->assertOk()
            ->assertJsonPath('data.amount_cents', 2400)
            ->assertJsonPath('data.payment_intent_id', 'pi_ex');

        [$index, $request] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame(['2400', 'gbp', 'manual'], [(string) $request['params']['amount'], $request['params']['currency'], $request['params']['capture_method']]);
        $this->assertSame(['4', 'express_checkout'], [$request['params']['metadata']['store_id'], $request['params']['metadata']['checkout_type']]);
    }

    public function test_create_intent_applies_automatic_promotions(): void
    {
        \App\Models\Promotion::create([
            'store_id' => self::STORE_ID, 'name' => '10% off', 'status' => 'active', 'currency' => 'any', 'can_combine' => true,
            'conditions' => ['condition' => ['type' => 'none'], 'reward' => ['type' => 'discount_subtotal', 'discountType' => 'percentage', 'value' => 10]],
        ]);
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('requires_payment_method', 2200));

        // 20.00 GBP - 10% + 4.00 GBP shipping.
        $this->express('create-intent', ['currency' => 'GBP'])->assertOk()->assertJsonPath('data.amount_cents', 2200);
    }

    public function test_create_intent_defaults_to_the_store_currency_and_refuses_display_only_currencies(): void
    {
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('requires_payment_method', 2900, 'usd'));

        $this->express('create-intent', ['currency' => null])->assertOk()->assertJsonPath('data.amount_cents', 2900);
        [$index, $request] = $this->stripeRequestTo('POST', '/v1/payment_intents');
        $this->assertSame(['usd', 'acct_us'], [$request['params']['currency'], $this->stripeApi->stripeAccountHeaderFor($index)]);

        $this->express('create-intent', ['currency' => 'PKR'])->assertStatus(422)->assertJsonPath('chargeCurrency', 'USD');
        $this->express('create-intent', ['currency' => 'EUR'])->assertNotFound();
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/payment_intents'));
    }

    public function test_update_intent_reprices_the_intent_on_its_own_account(): void
    {
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_ex', $this->intent('requires_payment_method', 2000))
            ->on('POST', '/v1/payment_intents/pi_ex', $this->intent('requires_payment_method', 2400));

        // camelCase key; the client's shippingCost is ignored.
        $this->express('update-intent', ['paymentIntentId' => 'pi_ex', 'currency' => 'GBP', 'shippingCost' => 0])
            ->assertOk()
            ->assertJsonMissingPath('data.payment_intent_id')
            ->assertJsonPath('data.paymentIntentId', 'pi_ex')
            ->assertJsonMissingPath('data.amount_cents')
            ->assertJsonPath('data.amountCents', 2400);

        [$index, $request] = $this->stripeRequestTo('POST', '/v1/payment_intents/pi_ex');
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame('2400', (string) $request['params']['amount']);
        $this->assertSame('4', $request['params']['metadata']['store_id']);

        // The original snake_case key still works.
        $this->express('update-intent', ['payment_intent_id' => 'pi_ex', 'currency' => 'GBP'])->assertOk();
    }

    public function test_update_intent_refuses_intents_it_cannot_prove_are_this_stores(): void
    {
        $foreign = $this->intent('requires_payment_method', 2000);
        $foreign['metadata']['store_id'] = '99';
        $this->stripeApi->on('GET', '/v1/payment_intents/pi_ex', $foreign);
        $this->express('update-intent', ['paymentIntentId' => 'pi_ex', 'currency' => 'GBP'])->assertForbidden();

        // Not on this currency's account (Stripe: resource_missing).
        $this->express('update-intent', ['paymentIntentId' => 'pi_other', 'currency' => 'GBP'])->assertForbidden();

        // Already authorized: no longer updatable.
        $this->stripeApi->on('GET', '/v1/payment_intents/pi_ex', $this->intent('requires_capture', 2400));
        $this->express('update-intent', ['paymentIntentId' => 'pi_ex', 'currency' => 'GBP'])->assertStatus(422);

        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_ex'));
    }

    public function test_paid_express_intent_becomes_an_order_through_place_order(): void
    {
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('requires_payment_method', 2400));
        $this->express('create-intent', ['currency' => 'GBP'])->assertOk();

        // The wallet confirmed the intent in the browser (authorize-only).
        $authorized = $this->intent('requires_capture', 2400);
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_ex', $authorized)
            ->on('POST', '/v1/payment_intents/pi_ex', $authorized)
            ->on('GET', '/v1/charges/ch_pi_ex', ['id' => 'ch_pi_ex', 'object' => 'charge', 'outcome' => ['risk_level' => 'normal', 'risk_score' => 5]])
            ->on('GET', '/v1/payment_methods/pm_wallet', ['id' => 'pm_wallet', 'object' => 'payment_method', 'type' => 'card', 'billing_details' => ['address' => []]]);

        $payload = [
            'paymentMethodId' => 'pm_wallet', 'paymentIntentId' => 'pi_ex', 'paymentMethod' => 'Apple Pay', 'paymentMethodCode' => 'stripe',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Test Street', 'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            'isMultiAddress' => false, 'amount' => 2400, 'method_id' => 1, 'service_type' => 'GROUND',
            'destination' => ['country_code' => 'GB'],
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 0.8],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ];
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-express', 'Idempotency-Key' => 'express-1'];

        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertOk()->assertJsonPath('status', true);
        // No second PaymentIntent: the express one is verified and recorded.
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/payment_intents'));
        $payment = DB::table('payments')->first();
        $this->assertSame(['pi_ex', 'authorized', 'acct_gb'], [$payment->stripe_session_id, $payment->payment_status, $payment->stripe_account_id]);

        // Resubmitting returns the same order.
        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertOk();
        $this->assertSame([1, 1], [DB::table('orders')->count(), DB::table('payments')->count()]);
        // sendReceiptEmail off: Stripe is never given a receipt email.
        $this->assertSame([], $this->receiptRequests());
    }

    /**
     * sendReceiptEmail on, authorize-only: the wallet-confirmed intent had
     * no email, so the order email is set on it once the order exists;
     * Stripe sends the receipt when the payment succeeds (capture). Once only.
     */
    public function test_express_authorization_gets_the_order_email_as_its_receipt_email(): void
    {
        $this->gbpSettings(['send_receipt_email' => true]);
        $this->stripeApi->on('POST', '/v1/payment_intents', $this->intent('requires_payment_method', 2400));
        $this->express('create-intent', ['currency' => 'GBP'])->assertOk();
        $authorized = $this->intent('requires_capture', 2400);
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_ex', $authorized)
            ->on('POST', '/v1/payment_intents/pi_ex', $authorized)
            ->on('GET', '/v1/charges/ch_pi_ex', ['id' => 'ch_pi_ex', 'object' => 'charge'])
            ->on('GET', '/v1/payment_methods/pm_wallet', ['id' => 'pm_wallet', 'object' => 'payment_method', 'type' => 'card', 'billing_details' => ['address' => []]]);

        $this->placeExpressOrder()->assertOk()->assertJsonPath('status', true);
        $this->placeExpressOrder()->assertOk();

        $receipts = $this->receiptRequests();
        $this->assertCount(1, $receipts);
        [$index, $request] = $receipts[0];
        $this->assertSame(['POST', '/v1/payment_intents/pi_ex', 'ada@example.test'], [$request['method'], $request['path'], $request['params']['receipt_email']]);
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/charges/ch_pi_ex'));
    }

    /**
     * sendReceiptEmail on, automatic capture: the payment already succeeded
     * in the browser, so the receipt email is set on its Charge (Stripe
     * sends a receipt when it is set), on the connected account.
     */
    public function test_express_payment_already_captured_gets_its_receipt_through_the_charge(): void
    {
        $this->gbpSettings(['send_receipt_email' => true, 'transaction_type' => 'authorize_capture']);
        $created = array_replace($this->intent('requires_payment_method', 2400), ['capture_method' => 'automatic']);
        $this->stripeApi->on('POST', '/v1/payment_intents', $created);
        $this->express('create-intent', ['currency' => 'GBP'])->assertOk();
        $succeeded = array_replace($this->intent('succeeded', 2400), ['capture_method' => 'automatic', 'latest_charge' => 'ch_pi_ex']);
        $charge = ['id' => 'ch_pi_ex', 'object' => 'charge'];
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_ex', $succeeded)
            ->on('POST', '/v1/payment_intents/pi_ex', $succeeded)
            ->on('GET', '/v1/charges/ch_pi_ex', $charge)
            ->on('POST', '/v1/charges/ch_pi_ex', $charge)
            ->on('GET', '/v1/payment_methods/pm_wallet', ['id' => 'pm_wallet', 'object' => 'payment_method', 'type' => 'card', 'billing_details' => ['address' => []]]);

        $this->placeExpressOrder()->assertOk()->assertJsonPath('status', true);
        $this->placeExpressOrder()->assertOk();

        $receipts = $this->receiptRequests();
        $this->assertCount(1, $receipts);
        [$index, $request] = $receipts[0];
        $this->assertSame(['POST', '/v1/charges/ch_pi_ex', 'ada@example.test'], [$request['method'], $request['path'], $request['params']['receipt_email']]);
        $this->assertSame('acct_gb', $this->stripeApi->stripeAccountHeaderFor($index));
        $this->assertSame('completed', DB::table('payments')->value('payment_status'));
    }

    private function gbpSettings(array $settings): void
    {
        $connection = \App\Models\StoreStripeCurrencyConnection::forStore(self::STORE_ID)->forCurrency('GBP')->firstOrFail();
        $connection->configuration = array_replace($connection->configuration ?? [], $settings);
        $connection->save();
    }

    private function placeExpressOrder()
    {
        return $this->postJson('/api/web/orders/place-order', [
            'paymentMethodId' => 'pm_wallet', 'paymentIntentId' => 'pi_ex', 'paymentMethod' => 'Apple Pay', 'paymentMethodCode' => 'stripe',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Test Street', 'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            'isMultiAddress' => false, 'amount' => 2400, 'method_id' => 1, 'service_type' => 'GROUND',
            'destination' => ['country_code' => 'GB'],
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 0.8],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-express', 'Idempotency-Key' => 'express-receipt']);
    }

    /** @return array<int, array{0: int, 1: array}> Stripe requests that set a receipt email. */
    private function receiptRequests(): array
    {
        $found = [];
        foreach ($this->stripeApi->requests as $i => $request) {
            if (array_key_exists('receipt_email', $request['params'])) {
                $found[] = [$i, $request];
            }
        }

        return $found;
    }

    public function test_express_intent_that_no_longer_matches_the_checkout_is_released_once(): void
    {
        // The wallet authorized 20.00 before the checkout changed; the
        // checkout now costs 24.00, so the intent cannot become this order.
        $authorized = $this->intent('requires_capture', 2000);
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_ex', $authorized)
            ->on('POST', '/v1/payment_intents/pi_ex/cancel', $this->intent('canceled', 2000))
            ->on('GET', '/v1/payment_methods/pm_wallet', ['id' => 'pm_wallet', 'object' => 'payment_method', 'type' => 'card', 'billing_details' => ['address' => []]]);

        $payload = $this->expressOrderPayload();
        $headers = ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-express', 'Idempotency-Key' => 'express-2'];

        $this->postJson('/api/web/orders/place-order', $payload, $headers)
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'This payment does not match the current checkout. Start the payment again.')
            ->assertJsonPath('reason', 'express_payment_released')
            ->assertJsonPath('paymentReleased', true);
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_ex/cancel'));
        $this->assertSame([0, 0], [DB::table('orders')->count(), DB::table('payments')->count()]);

        // A retry re-reads the intent (now canceled) and cancels nothing again.
        $this->stripeApi->on('GET', '/v1/payment_intents/pi_ex', $this->intent('canceled', 2000));
        $this->postJson('/api/web/orders/place-order', $payload, $headers)->assertStatus(422);
        $this->assertSame(1, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_ex/cancel'));
    }

    public function test_mismatched_express_intent_is_not_released_without_its_payment_method(): void
    {
        $this->stripeApi->on('GET', '/v1/payment_intents/pi_ex', $this->intent('requires_capture', 2000))
            ->on('GET', '/v1/payment_methods/pm_someone_else', ['id' => 'pm_someone_else', 'object' => 'payment_method', 'type' => 'card', 'billing_details' => ['address' => []]]);

        // The caller does not hold the intent's PaymentMethod: nothing is released.
        $payload = $this->expressOrderPayload(['paymentMethodId' => 'pm_someone_else']);
        $this->postJson('/api/web/orders/place-order', $payload, ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-express'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This payment does not match the current checkout. Start the payment again.')
            ->assertJsonMissingPath('paymentReleased');
        $this->assertSame(0, $this->stripeRequestCount('POST', '/v1/payment_intents/pi_ex/cancel'));
    }

    private function expressOrderPayload(array $overrides = []): array
    {
        return array_replace([
            'paymentMethodId' => 'pm_wallet', 'paymentIntentId' => 'pi_ex', 'paymentMethod' => 'Apple Pay', 'paymentMethodCode' => 'stripe',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Test Street', 'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            'isMultiAddress' => false, 'amount' => 2400, 'method_id' => 1, 'service_type' => 'GROUND',
            'destination' => ['country_code' => 'GB'],
            'selectedCurrency' => ['id' => $this->gbpId, 'exchangeRate' => 0.8],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], $overrides);
    }

    private function express(string $action, array $overrides = [])
    {
        $body = array_filter(array_replace([
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'methodId' => 1,
            'serviceType' => 'GROUND',
            'destination' => ['countryCode' => 'GB'],
        ], $overrides), fn ($value) => $value !== null);

        return $this->postJson('/api/web/stripe/express-checkout/' . $action, $body, ['X-Store-Hash' => self::STORE_HASH]);
    }

    private function intent(string $status, int $amount, string $currency = 'gbp'): array
    {
        return [
            'id' => 'pi_ex', 'object' => 'payment_intent', 'status' => $status, 'amount' => $amount,
            'currency' => $currency, 'capture_method' => 'manual', 'livemode' => false,
            'client_secret' => 'pi_ex_secret',
            'payment_method' => $status === 'requires_payment_method' ? null : 'pm_wallet',
            'latest_charge' => $status === 'requires_capture' ? 'ch_pi_ex' : null,
            'metadata' => ['store_id' => (string) self::STORE_ID, 'checkout_type' => 'express_checkout', 'currency' => $currency],
        ];
    }

    private function stripeRequestCount(string $method, string $path): int
    {
        return count(array_filter($this->stripeApi->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path));
    }

    /** @return array{0: int, 1: array} */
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

    private function currency(string $code, float $rate, bool $default = false, bool $transactional = true): int
    {
        return DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $code,
            'exchange_rate' => $rate, 'decimal_places' => 2, 'enabled' => true,
            'is_default' => $default, 'is_transactional' => $transactional,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
