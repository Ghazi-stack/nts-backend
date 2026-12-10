<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Mail\OrderPlacedMail;
use App\Mail\WelcomeLoginMail;
use App\Models\Order;
use App\Services\FedEx\ShippingRateService;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Creating or saving a draft order from the dashboard never emails the
 * customer (no order confirmation, no welcome email); placing the draft
 * does. Placed dashboard and storefront orders keep their confirmation.
 *
 * Dashboard actions are invoked directly (auth/permission middleware is not
 * exercised); the storefront order goes through its full HTTP route.
 *
 * @group mysql
 */
class DashboardDraftOrderEmailTest extends MysqlIntegrationTestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 4;
    private const ADMIN_EMAIL = 'orders-admin@example.test';

    private int $usdId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
            'app.debug' => false,
            // The admin copy is configured: drafts must not send it either.
            'mail.admin_notification_address' => self::ADMIN_EMAIL,
        ]);
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID,
            'name' => 'Test store', 'base_url' => 'https://shop.example.test', 'provisioning_status' => 'active',
            'tenant_database' => DB::connection('tenant')->getDatabaseName(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldReceive('getCheckoutShippingRates')->byDefault()->andReturn(['success' => true, 'rates' => [[
            'method_id' => 1, 'service_type' => 'GROUND', 'display_name' => 'Ground', 'total_charge' => 0.0,
        ]]]);
        $this->app->instance(ShippingRateService::class, $shipping);

        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID,
            'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->usdId = DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$',
            'exchange_rate' => 1, 'decimal_places' => 2, 'enabled' => true,
            'is_default' => true, 'is_transactional' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25.00,
            'current_stock' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // 1. Draft, existing customer.
    public function test_draft_for_an_existing_customer_sends_no_email(): void
    {
        $customerId = $this->existingCustomer();

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['isDraft' => true]));

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(1, (int) DB::table('orders')->value('is_draft'));
        Mail::assertNothingSent();
    }

    // 2. Draft, new customer: no order email and no welcome email.
    public function test_draft_for_a_new_customer_sends_no_email(): void
    {
        $response = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload(['isDraft' => true]));

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(1, (int) DB::table('orders')->value('is_draft'));
        $this->assertSame(1, DB::table('customers')->where('email', 'new.customer@example.test')->count());
        Mail::assertNotSent(OrderPlacedMail::class);
        Mail::assertNotSent(WelcomeLoginMail::class);
        Mail::assertNothingSent();
        $this->assertTrue(DB::table('order_timelines')->where('event_type', 'welcome_email_held')->exists());
    }

    // The welcome email held by a new customer's draft is sent when it is placed, once.
    public function test_placing_a_new_customers_draft_sends_the_held_welcome_email_once(): void
    {
        $this->assertSame(200, $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload(['isDraft' => true]))->status());
        $draftId = (int) DB::table('orders')->value('id');
        // A second draft of the same customer (as a multi-destination request makes).
        $customerId = (int) DB::table('orders')->where('id', $draftId)->value('customer_id');
        $secondId = $this->draftOrder($customerId);
        DB::table('order_timelines')->insert([
            'order_id' => $secondId, 'store_id' => self::STORE_ID, 'event_type' => 'welcome_email_held',
            'title' => 'Welcome email held until the order is placed', 'icon' => 'dot', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Mail::assertNothingSent();

        $this->assertSame(200, $this->update($draftId, ['isDraft' => false])->status());
        Mail::assertSent(WelcomeLoginMail::class, 1);
        Mail::assertSent(WelcomeLoginMail::class, fn ($mail) => $mail->hasTo('new.customer@example.test'));
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo('new.customer@example.test'));

        $this->assertSame(200, $this->update($secondId, ['isDraft' => false])->status());
        Mail::assertSent(WelcomeLoginMail::class, 1);
    }

    // A draft of an existing customer holds nothing: placing it sends no welcome email.
    public function test_placing_an_existing_customers_draft_sends_no_welcome_email(): void
    {
        $orderId = $this->draftOrder($this->existingCustomer());

        $this->assertSame(200, $this->update($orderId, ['isDraft' => false])->status());

        Mail::assertNotSent(WelcomeLoginMail::class);
    }

    // 3. Draft saved again (update, still a draft).
    public function test_saving_a_draft_sends_no_email(): void
    {
        $orderId = $this->draftOrder($this->existingCustomer());

        $response = $this->update($orderId, ['isDraft' => true, 'comments' => 'Quote', 'products' => [['product_id' => $this->productId, 'quantity' => 2]]]);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(1, (int) DB::table('orders')->where('id', $orderId)->value('is_draft'));
        Mail::assertNothingSent();
    }

    // 4. Draft placed from the dashboard: confirmed once, with its order number.
    public function test_placing_a_draft_sends_its_order_confirmation(): void
    {
        $orderId = $this->draftOrder($this->existingCustomer());

        $response = $this->update($orderId, ['isDraft' => false]);

        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame(0, (int) $order->is_draft);
        $this->assertSame('1001', (string) $order->order_number);
        Mail::assertSent(OrderPlacedMail::class, 2);
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo('existing@example.test')
            && $mail->order->id === $orderId && $mail->order->is_draft === false);
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo(self::ADMIN_EMAIL));
    }

    public function test_placing_a_draft_with_email_invoice_off_sends_nothing(): void
    {
        $orderId = $this->draftOrder($this->existingCustomer(), ['email_invoice' => false]);

        $this->assertSame(200, $this->update($orderId, ['isDraft' => false])->status());

        $this->assertSame(0, (int) DB::table('orders')->where('id', $orderId)->value('is_draft'));
        Mail::assertNothingSent();
    }

    // 5. Placed dashboard orders keep their confirmation.
    public function test_placed_dashboard_order_for_an_existing_customer_is_confirmed(): void
    {
        $this->offerCashOnDelivery();
        $customerId = $this->existingCustomer();

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId));

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(0, (int) DB::table('orders')->value('is_draft'));
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo('existing@example.test'));
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo(self::ADMIN_EMAIL));
    }

    public function test_placed_dashboard_order_for_a_new_customer_is_confirmed_and_welcomed(): void
    {
        $this->offerCashOnDelivery();
        $response = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload());

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(0, (int) DB::table('orders')->value('is_draft'));
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo('new.customer@example.test'));
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo(self::ADMIN_EMAIL));
        Mail::assertSent(WelcomeLoginMail::class, fn ($mail) => $mail->hasTo('new.customer@example.test'));
    }

    public function test_placed_dashboard_order_with_email_invoice_off_sends_no_confirmation(): void
    {
        $this->offerCashOnDelivery();
        $customerId = $this->existingCustomer();

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['emailInvoice' => false]));

        $this->assertSame(200, $response->status(), $response->getContent());
        Mail::assertNotSent(OrderPlacedMail::class);
    }

    // 6. Storefront orders keep their confirmation.
    public function test_placed_storefront_order_is_confirmed(): void
    {
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode(['delivery_information' => 'Pay the courier.']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->postJson('/api/web/orders/place-order', [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Test Street', 'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            'isMultiAddress' => false, 'amount' => 2500, 'shippingCost' => 0,
            'method_id' => 1, 'service_type' => 'GROUND', 'destination' => ['country_code' => 'GB'],
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
        ], ['X-Store-Hash' => self::STORE_HASH, 'X-Session-ID' => 'guest-session-from-test', 'Idempotency-Key' => 'checkout-attempt-1'])
            ->assertOk()
            ->assertJsonPath('status', true);

        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo('ada@example.test'));
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo(self::ADMIN_EMAIL));
    }

    /**
     * Backstop for any other sender, queued mail included: the mailer itself
     * cancels an order confirmation of a draft, and sends a placed order's.
     */
    public function test_the_mailer_never_sends_an_order_confirmation_of_a_draft(): void
    {
        $customerId = $this->existingCustomer();
        $draft = Order::findOrFail($this->draftOrder($customerId));
        $mailer = (new MailManager($this->app))->mailer('array');

        $this->assertNull($mailer->to('existing@example.test')->send(new OrderPlacedMail($draft, $draft->customer, self::STORE_ID)));

        $draft->forceFill(['is_draft' => false, 'order_number' => '1001'])->save();
        $placed = Order::findOrFail($draft->id);
        $this->assertNotNull($mailer->to('existing@example.test')->send(new OrderPlacedMail($placed, $placed->customer, self::STORE_ID)));
    }

    // 7. Dashboard payment methods.
    public function test_manual_payment_for_an_existing_customer_is_paid_described_and_invoiced(): void
    {
        $customerId = $this->existingCustomer();

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, [
            'paymentMethod' => ['method' => 'manual_payment', 'description' => '  Paid by phone, ref 42  ', 'emailInvoice' => true],
        ]));

        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->first();
        $this->assertSame('Awaiting Fulfillment', $order->status);
        $this->assertSame('1001', (string) $order->order_number);
        $this->assertSame('Manual payment', DB::table('billing_information')->where('id', $order->billing_information_id)->value('payment_method'));

        $payment = DB::table('payments')->where('order_id', $order->id)->first();
        $this->assertNotNull($payment);
        $this->assertNull($payment->stripe_session_id);
        $this->assertSame('manual_payment', $payment->payment_method);
        $this->assertSame('Paid by phone, ref 42', $payment->description);
        $this->assertSame('completed', $payment->payment_status);
        $this->assertEquals(25.0, (float) $payment->amount);
        // Order detail (OrderResource with its payment, as show-order renders it).
        $detail = (new \App\Http\Resources\OrderResource(Order::with('payment')->findOrFail($order->id)))->resolve();
        $this->assertSame('completed', $detail['payment']['payment_status']);
        $this->assertSame('manual_payment', $detail['payment']['paymentMethod']);
        $this->assertSame('Paid by phone, ref 42', $detail['payment']['description']);

        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo('existing@example.test'));
        $this->assertSame(1, DB::table('order_timelines')->where('order_id', $order->id)->where('event_type', 'payment_received')->count());
    }

    public function test_manual_payment_for_a_new_customer_needs_no_description_and_respects_email_invoice_off(): void
    {
        $response = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload([
            'paymentMethod' => ['method' => 'manual_payment', 'emailInvoice' => false],
        ]));

        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->first();
        $this->assertSame('Awaiting Fulfillment', $order->status);
        $this->assertSame(0, (int) $order->email_invoice);
        $payment = DB::table('payments')->where('order_id', $order->id)->first();
        $this->assertSame('manual_payment', $payment->payment_method);
        $this->assertNull($payment->description);
        $this->assertSame('completed', $payment->payment_status);

        Mail::assertNotSent(OrderPlacedMail::class);
    }

    public function test_offline_methods_must_be_offered_for_the_currency_and_keep_their_status(): void
    {
        $customerId = $this->existingCustomer();

        // Not offered by the store: refused, nothing is created.
        $refused = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId));
        $this->assertSame(422, $refused->status(), $refused->getContent());
        $this->assertSame(0, DB::table('orders')->count());

        // Offered: placed as before (Awaiting Payment, no payment record).
        $this->offerCashOnDelivery();
        $placed = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, [
            'paymentMethod' => ['method' => 'cash_on_delivery'],
        ]));
        $this->assertSame(200, $placed->status(), $placed->getContent());
        $this->assertSame('Awaiting Payment', DB::table('orders')->value('status'));
        $this->assertSame(0, DB::table('payments')->count());

        // Wallets, PayPal and unknown names cannot be taken from the dashboard.
        foreach (['paypal', 'apple_pay', 'gift card'] as $method) {
            $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['paymentMethod' => ['method' => $method]]));
            $this->assertSame(422, $response->status(), $method);
        }
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_a_repeated_manual_payment_request_returns_the_first_order_and_sends_one_invoice(): void
    {
        $customerId = $this->existingCustomer();
        $staffId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Staff', 'email' => 'staff@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $staff = \App\Models\User::findOrFail($staffId);
        \Laravel\Sanctum\Sanctum::actingAs($staff);
        $payload = $this->existingCustomerPayload($customerId, ['paymentMethod' => ['method' => 'manual_payment', 'emailInvoice' => true]]);

        $first = $this->dashboard('storeFromDashboard', $payload);
        $retry = $this->dashboard('storeFromDashboard', $payload);

        $this->assertSame(200, $first->status(), $first->getContent());
        $this->assertSame(200, $retry->status(), $retry->getContent());
        $this->assertSame('Order already placed successfully.', $retry->getData(true)['message']);
        $this->assertSame($first->getData(true)['data']['id'], $retry->getData(true)['data']['id']);
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('payments')->count());
        Mail::assertSent(OrderPlacedMail::class, fn ($mail) => $mail->hasTo('existing@example.test'));
        Mail::assertSent(OrderPlacedMail::class, 2); // one customer copy + one admin copy
    }

    // ---------------------------------------------------------------

    private function offerCashOnDelivery(): void
    {
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode(['delivery_information' => 'Pay the courier.']),
            'created_at' => now(), 'updated_at' => now(),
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

    private function update(int $orderId, array $payload)
    {
        $request = Request::create("/api/dashboard/orders/update-order/{$orderId}?isDraft=1", 'PUT', $payload);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return app(OrderController::class)->updateFromDashboard($request, (string) $orderId);
    }

    private function existingCustomer(): int
    {
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => 'existing@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('users')->insert([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Grace Hopper',
            'email' => 'existing@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $customerId;
    }

    private function draftOrder(int $customerId, array $overrides = []): int
    {
        $orderId = DB::table('orders')->insertGetId(array_replace([
            'store_id' => self::STORE_ID, 'order_number' => null, 'is_draft' => true,
            'status' => 'Incomplete', 'customer_id' => $customerId, 'total_amount' => 25, 'shipping_cost' => 0,
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1, 'email_invoice' => true,
            'billing_address' => json_encode(['firstName' => 'Grace', 'lastName' => 'Hopper', 'email' => 'existing@example.test']),
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides));
        DB::table('order_items')->insert([
            'store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $this->productId, 'quantity' => 1,
            'price' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $orderId;
    }

    /** A placed order paid offline (no Stripe call). */
    private function existingCustomerPayload(int $customerId, array $overrides = []): array
    {
        return array_replace([
            'customerId' => $customerId,
            'amount' => 2500,
            'selectedCurrency' => ['id' => $this->usdId, 'exchangeRate' => 1],
            'paymentMethod' => ['method' => 'Cash on delivery'],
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
            'paymentMethod' => ['method' => 'Cash on delivery'],
            'products' => [['product_id' => $this->productId, 'quantity' => 1]],
            'billingInformation' => [
                'firstName' => 'Alan', 'lastName' => 'Turing', 'addressLine1' => '3 Test Lane',
                'city' => 'London', 'state' => 'LDN', 'zip' => 'N3', 'country' => 'GB',
            ],
        ], $overrides);
    }
}
