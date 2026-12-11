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
        // A placed offline order awaits payment (only manual_payment awaits fulfillment), with the configured method name.
        $this->assertSame('Awaiting Payment', DB::table('orders')->value('status'));
        $this->assertSame('Cash on delivery', DB::table('billing_information')->value('payment_method'));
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
        $this->assertSame('Awaiting Fulfillment', $response->getData(true)['data']['status'], 'The response matches the saved status.');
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
        $this->assertSame('Awaiting Fulfillment', $response->getData(true)['data'][0]['status'], 'The response matches the saved status.');
        $this->assertSame(0, (int) $order->email_invoice);
        $payment = DB::table('payments')->where('order_id', $order->id)->first();
        $this->assertSame('manual_payment', $payment->payment_method);
        $this->assertNull($payment->description);
        $this->assertSame('completed', $payment->payment_status);

        Mail::assertNotSent(OrderPlacedMail::class);
    }

    public function test_offline_methods_must_be_offered_for_the_currency_and_await_payment(): void
    {
        $customerId = $this->existingCustomer();

        // Not offered by the store: refused, nothing is created.
        $refused = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId));
        $this->assertSame(422, $refused->status(), $refused->getContent());
        $this->assertSame(0, DB::table('orders')->count());

        // Offered: placed, awaiting payment (only manual_payment awaits
        // fulfillment), no payment record, saved with the method's configured name.
        $this->offerCashOnDelivery();
        $placed = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, [
            'paymentMethod' => ['method' => 'cash_on_delivery'],
        ]));
        $this->assertSame(200, $placed->status(), $placed->getContent());
        $this->assertSame('Awaiting Payment', DB::table('orders')->value('status'));
        $this->assertSame('Cash on delivery', DB::table('billing_information')->value('payment_method'));
        $this->assertSame('Cash on delivery', $placed->getData(true)['data']['billingInformation']['paymentMethod']);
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

    // Every offline method: awaiting payment (only manual_payment awaits
    // fulfillment), saved and shown with the store's own name (the catalog
    // name when the store has none).
    public function test_every_offline_method_awaits_payment_with_its_configured_name(): void
    {
        $names = [
            'bank_deposit' => 'Wire transfer', 'cash_on_delivery' => 'Cash on delivery', 'check' => 'Cheque',
            'money_order' => 'Money order', 'pay_in_store' => '',
        ];
        foreach ($names as $code => $name) {
            $this->offerOfflineMethod($code, $name);
        }
        $expected = array_replace($names, ['pay_in_store' => 'Pay in-store']);
        $customerId = $this->existingCustomer();

        foreach ($expected as $code => $name) {
            $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['paymentMethod' => ['method' => $code]]));
            $this->assertSame(200, $response->status(), $code . ': ' . $response->getContent());
            $order = DB::table('orders')->orderByDesc('id')->first();
            $this->assertSame('Awaiting Payment', $order->status, $code);
            $this->assertSame('Awaiting Payment', $response->getData(true)['data']['status'], $code . ': the response matches the saved status');
            $this->assertSame($name, DB::table('billing_information')->where('id', $order->billing_information_id)->value('payment_method'), $code);
            $this->assertSame($name, $response->getData(true)['data']['billingInformation']['paymentMethod'], $code);
        }

        $new = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload(['paymentMethod' => ['method' => 'Wire transfer']]));
        $this->assertSame(200, $new->status(), $new->getContent());
        $this->assertSame('Awaiting Payment', DB::table('orders')->orderByDesc('id')->value('status'));
        $this->assertSame('Awaiting Payment', $new->getData(true)['data'][0]['status']);
        $this->assertSame('Wire transfer', $new->getData(true)['data'][0]['billingInformation']['paymentMethod']);

        // Orders saved with a method code are shown with the configured name;
        // other values (card, manual payment) are unchanged.
        foreach (['bank_deposit' => 'Wire transfer', 'check' => 'Cheque', 'Credit Card (Via Stripe)' => 'Credit Card (Via Stripe)', 'Manual payment' => 'Manual payment'] as $stored => $shown) {
            DB::table('billing_information')->where('id', $order->billing_information_id)->update(['payment_method' => $stored]);
            $this->app->forgetScopedInstances();
            $detail = $this->orderDetail($order->id);
            $this->assertSame($shown, $detail['billingInformation']['paymentMethod'], $stored);
        }
        // A draft takes no payment: its status is unchanged.
        $draft = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['isDraft' => true, 'paymentMethod' => ['method' => 'bank_deposit']]));
        $this->assertSame(200, $draft->status(), $draft->getContent());
        $this->assertSame('Awaiting Payment', DB::table('orders')->orderByDesc('id')->value('status'));
    }

    // 9. Address book (isSaveAddressForBilling / isSaveAddressForShipping).
    public function test_existing_customer_orders_save_billing_and_shipping_addresses_by_their_flags(): void
    {
        $this->offerCashOnDelivery();
        $customerId = $this->existingCustomer();
        $billing = ['firstName' => 'Grace', 'lastName' => 'Hopper', 'email' => 'existing@example.test', 'addressLine1' => '9 Billing Way', 'city' => 'Leeds', 'zip' => 'LS1', 'country' => 'GB'];
        $place = fn (array $overrides) => $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, $overrides + ['billingAddress' => $billing]));

        // Flags off or omitted: nothing is saved.
        $this->assertSame(200, $place(['isSaveAddressForBilling' => false])->status());
        $this->assertSame(0, DB::table('customer_addresses')->count());

        // Billing only.
        $this->assertSame(200, $place(['isSaveAddressForBilling' => true])->status());
        $this->assertSame(['9 Billing Way'], DB::table('customer_addresses')->where('customer_id', $customerId)->pluck('address_line_1')->all());
        $saved = DB::table('customer_addresses')->first();
        $this->assertSame(self::STORE_ID, (int) $saved->store_id);
        $this->assertSame('Residential', $saved->type);
        $this->assertSame(1, (int) $saved->is_default, 'The first address becomes the default.');

        // The same billing address again (different case and spacing): no duplicate.
        $this->assertSame(200, $place(['isSaveAddressForBilling' => true, 'billingAddress' => ['addressLine1' => ' 9 BILLING WAY '] + $billing])->status());
        $this->assertSame(1, DB::table('customer_addresses')->count());

        // Shipping only: the shipping address (billingInformation) is added; the default is kept.
        $this->assertSame(200, $place(['isSaveAddressForShipping' => true])->status());
        $this->assertEqualsCanonicalizing(['9 Billing Way', '2 Test Road'], DB::table('customer_addresses')->pluck('address_line_1')->all());
        $this->assertSame(1, DB::table('customer_addresses')->where('is_default', true)->count());

        // Both flags, both already saved: nothing new. A changed address is saved.
        $this->assertSame(200, $place(['isSaveAddressForBilling' => true, 'isSaveAddressForShipping' => true])->status());
        $this->assertSame(2, DB::table('customer_addresses')->count());
        $this->assertSame(200, $place(['isSaveAddressForShipping' => true, 'billingInformation' => ['addressLine1' => '4 New Road'] + $this->existingCustomerPayload($customerId)['billingInformation']])->status());
        $this->assertSame(3, DB::table('customer_addresses')->count());
        $this->assertSame(0, DB::table('customer_addresses')->where('customer_id', '!=', $customerId)->count());
    }

    public function test_new_customer_orders_save_one_address_when_billing_and_shipping_match(): void
    {
        $this->offerCashOnDelivery();
        $address = ['firstName' => 'Alan', 'lastName' => 'Turing', 'addressLine1' => '3 Test Lane', 'city' => 'London', 'state' => 'LDN', 'zip' => 'N3', 'country' => 'GB'];

        $response = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload([
            'billingAddress' => $address, 'isSaveAddressForBilling' => true, 'isSaveAddressForShipping' => true,
        ]));

        $this->assertSame(200, $response->status(), $response->getContent());
        $rows = DB::table('customer_addresses')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Residential', $rows[0]->type);
        $this->assertSame(1, (int) $rows[0]->is_default);

        // Different billing and shipping addresses: both saved; flags off: none.
        $second = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload([
            'email' => 'second@example.test', 'billingAddress' => ['addressLine1' => '5 Other Street'] + $address,
            'isSaveAddressForBilling' => true, 'isSaveAddressForShipping' => true,
        ]));
        $this->assertSame(200, $second->status(), $second->getContent());
        $secondCustomer = (int) DB::table('customers')->where('email', 'second@example.test')->value('id');
        $this->assertEqualsCanonicalizing(['5 Other Street', '3 Test Lane'], DB::table('customer_addresses')->where('customer_id', $secondCustomer)->pluck('address_line_1')->all());

        $third = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload(['email' => 'third@example.test']));
        $this->assertSame(200, $third->status(), $third->getContent());
        $this->assertSame(0, DB::table('customer_addresses')->where('customer_id', (int) DB::table('customers')->where('email', 'third@example.test')->value('id'))->count());
    }

    // 10. Custom shipping and "None".
    public function test_custom_shipping_is_saved_charged_once_and_returned_everywhere(): void
    {
        $this->offerCashOnDelivery();
        $customerId = $this->existingCustomer();
        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldNotReceive('getCheckoutShippingRates');
        $this->app->instance(ShippingRateService::class, $shipping);
        $custom = ['method' => 'custom', 'name' => 'Same-day courier', 'cost' => 250];

        // A wrong amount is still refused (no bypass of the amount check).
        $mismatch = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['shippingMethod' => $custom, 'amount' => 2500]));
        $this->assertSame(422, $mismatch->status(), $mismatch->getContent());

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, [
            'shippingMethod' => $custom, 'amount' => 27500,
            // A configured method sent with it is not quoted.
            'methodId' => 1, 'destination' => ['countryCode' => 'GB'],
        ]));

        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->first();
        $this->assertEquals(250.0, (float) $order->shipping_cost);
        $this->assertEquals(275.0, (float) $order->total_amount, 'Products 25 + shipping 250, once.');
        $billing = DB::table('billing_information')->where('id', $order->billing_information_id)->first();
        $this->assertSame('custom', $billing->shipping_method);
        $this->assertSame('Same-day courier', json_decode($billing->shipping_data, true)['display_name']);
        $created = $response->getData(true)['data'];
        $this->assertSame('custom', $created['billingInformation']['shippingMethod']);
        $this->assertSame('Same-day courier', $created['billingInformation']['shippingData']);
        $this->assertEquals(250, $created['shippingCost']);

        // Order detail and list return the same.
        $detail = $this->orderDetail($order->id);
        $this->assertSame(['custom', 'Same-day courier'], [$detail['billingInformation']['shippingMethod'], $detail['billingInformation']['shippingData']]);
        $listed = $this->listOrders()[0]['data'][0];
        $this->assertSame(['custom', 'Same-day courier'], [$listed['billingInformation']['shippingMethod'], $listed['billingInformation']['shippingData']]);
        $this->assertEquals(250, $listed['shippingCost']);

        // New customer: the same.
        $new = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload(['shippingMethod' => $custom, 'amount' => 27500]));
        $this->assertSame(200, $new->status(), $new->getContent());
        $this->assertSame(['custom', 'Same-day courier'], [$new->getData(true)['data'][0]['billingInformation']['shippingMethod'], $new->getData(true)['data'][0]['billingInformation']['shippingData']]);
        $this->assertEquals(275.0, (float) DB::table('orders')->orderByDesc('id')->value('total_amount'));

        // A custom option needs a cost of 0 or more.
        foreach ([['method' => 'custom', 'name' => 'Courier'], ['method' => 'custom', 'cost' => -1]] as $invalid) {
            $refused = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['shippingMethod' => $invalid]));
            $this->assertSame(422, $refused->status(), $refused->getContent());
            $this->assertArrayHasKey('shippingMethod.cost', $refused->getData(true)['errors']);
        }
    }

    public function test_none_shipping_places_the_order_without_a_shipping_method(): void
    {
        $this->offerCashOnDelivery();
        $customerId = $this->existingCustomer();
        $shipping = Mockery::mock(ShippingRateService::class);
        $shipping->shouldNotReceive('getCheckoutShippingRates');
        $this->app->instance(ShippingRateService::class, $shipping);

        $response = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['shippingMethod' => ['method' => 'none']]));
        $new = $this->dashboard('storeNewCustomerOrder', $this->newCustomerPayload(['shippingMethod' => ['method' => 'none']]));
        $draft = $this->dashboard('storeFromDashboard', $this->existingCustomerPayload($customerId, ['isDraft' => true, 'shippingMethod' => ['method' => 'none']]));

        foreach ([$response, $new, $draft] as $result) {
            $this->assertSame(200, $result->status(), $result->getContent());
        }
        $this->assertSame(3, DB::table('orders')->count());
        foreach (DB::table('orders')->get() as $order) {
            $this->assertEquals(0.0, (float) $order->shipping_cost);
            $this->assertEquals(25.0, (float) $order->total_amount);
            $billing = DB::table('billing_information')->where('id', $order->billing_information_id)->first();
            $this->assertSame('none', $billing->shipping_method);
        }
        $this->assertSame(['shippingMethod' => 'none', 'shippingData' => 'No Shipping Method'], array_intersect_key(
            $response->getData(true)['data']['billingInformation'],
            ['shippingMethod' => 1, 'shippingData' => 1]
        ));
        $listed = $this->listOrders()[0]['data'];
        $this->assertSame(['none'], array_values(array_unique(array_column(array_column($listed, 'billingInformation'), 'shippingMethod'))));
        $this->assertSame(['No Shipping Method'], array_values(array_unique(array_column(array_column($listed, 'billingInformation'), 'shippingData'))));
    }

    // 8. Order list (list-orders).
    public function test_list_orders_sorts_by_order_number_with_a_fixed_number_of_queries(): void
    {
        // Inserted out of number order, so an id sort would differ.
        $this->seedListOrders(['1000', '1001', '998', '999']);
        [, $smallQueries] = $this->listOrders();
        $this->seedListOrders(['1002', '1003', '1004', '1005', '1006', '1007']);
        $started = microtime(true);
        [$large, $largeQueries] = $this->listOrders();
        $elapsedMs = (int) round((microtime(true) - $started) * 1000);

        if ($dump = getenv('NTS_DUMP_LIST_KEYS')) {
            file_put_contents($dump, json_encode(['queries' => [$smallQueries, $largeQueries], 'ms' => $elapsedMs, 'keys' => self::keyPaths($large), 'order' => array_column($large['data'], 'orderNumber')], JSON_PRETTY_PRINT));
        }

        // Sorted by the order number as a number ("1000" after "999"), newest first.
        $this->assertSame(['1007', '1006', '1005', '1004', '1003', '1002', '1001', '1000', '999', '998'], array_column($large['data'], 'orderNumber'));
        $this->assertSame(['998', '999', '1000'], array_column($this->listOrders('&sortDirection=ASC&perPage=3')[0]['data'], 'orderNumber'));
        // No query per order, item or product.
        $this->assertSame($smallQueries, $largeQueries, 'list-orders must not run a query per order.');
        // Stored offline codes are listed with the store's name; the filter
        // matches by code and by name.
        $this->assertSame(['Wire transfer'], array_values(array_unique(array_column(array_column($large['data'], 'billingInformation'), 'paymentMethod'))));
        $this->assertCount(10, $this->listOrders('&paymentMethod=bank_deposit')[0]['data']);
        $this->assertCount(10, $this->listOrders('&paymentMethod=Wire%20transfer')[0]['data']);
        $this->assertCount(0, $this->listOrders('&paymentMethod=check')[0]['data']);
        // totalOrders (counted in the list query) is unchanged: one placed order per customer.
        $this->assertSame([1], array_values(array_unique(array_column(array_column($large['data'], 'customer'), 'totalOrders'))));
    }

    // 11. Customer search (get-customers): same response, no query per customer/order.
    public function test_customer_search_returns_the_same_customers_with_a_fixed_number_of_queries(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 10:00:00'));
        $this->seedSearchCustomers(1, 3);
        [$small, $smallQueries] = $this->dashboardGet(\App\Http\Controllers\api\Admin\CustomerController::class, 'index', '/api/dashboard/customers/get-customers?page=1&pageSize=100&search=ahmed');
        $this->seedSearchCustomers(4, 8);
        $started = microtime(true);
        [$large, $largeQueries] = $this->dashboardGet(\App\Http\Controllers\api\Admin\CustomerController::class, 'index', '/api/dashboard/customers/get-customers?page=1&pageSize=100&search=ahmed');
        $elapsedMs = (int) round((microtime(true) - $started) * 1000);
        if ($dump = getenv('NTS_DUMP_CUSTOMERS')) {
            file_put_contents($dump, json_encode(['queries' => [$smallQueries, $largeQueries], 'ms' => $elapsedMs, 'body' => $large], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        // Only matching, non-guest customers of this store; newest first.
        $this->assertSame(8, $large['pagination']['total']);
        $this->assertSame(['Ahmed 8', 'Ahmed 7', 'Ahmed 6', 'Ahmed 5', 'Ahmed 4', 'Ahmed 3', 'Ahmed 2', 'Ahmed 1'], array_map(fn ($c) => $c['firstName'] . ' ' . $c['lastName'], $large['data']));
        // Placed orders only (the draft is not listed), split into current and past.
        $this->assertSame(2, $large['data'][0]['totalOrders']);
        $this->assertCount(1, $large['data'][0]['currentOrders']);
        $this->assertCount(1, $large['data'][0]['pastOrders']);
        // Pagination keeps working.
        [$page2] = $this->dashboardGet(\App\Http\Controllers\api\Admin\CustomerController::class, 'index', '/api/dashboard/customers/get-customers?page=2&pageSize=3&search=ahmed');
        $this->assertSame(['page' => 2, 'pageSize' => 3, 'lastPage' => 3], array_intersect_key($page2['pagination'], ['page' => 1, 'pageSize' => 1, 'lastPage' => 1]));
        $this->assertSame(['Ahmed 5', 'Ahmed 4', 'Ahmed 3'], array_map(fn ($c) => $c['firstName'] . ' ' . $c['lastName'], $page2['data']));

        $this->assertSame($smallQueries, $largeQueries, 'get-customers must not run a query per customer, order or product.');
    }

    // 12. Product search (products-filter): same response, no query per product.
    public function test_product_search_returns_the_same_products_with_a_fixed_number_of_queries(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 10:00:00'));
        $this->seedSearchProducts(1, 3);
        [, $smallQueries] = $this->dashboardGet(\App\Http\Controllers\api\Admin\ProductController::class, 'filterProducts', '/api/dashboard/products/products-filter?isName=bxg');
        $this->seedSearchProducts(4, 12);
        $started = microtime(true);
        [$large, $largeQueries] = $this->dashboardGet(\App\Http\Controllers\api\Admin\ProductController::class, 'filterProducts', '/api/dashboard/products/products-filter?isName=bxg');
        $elapsedMs = (int) round((microtime(true) - $started) * 1000);
        if ($dump = getenv('NTS_DUMP_PRODUCTS')) {
            file_put_contents($dump, json_encode(['queries' => [$smallQueries, $largeQueries], 'ms' => $elapsedMs, 'body' => $large], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        // Purchasable, in-stock matches of this store only, newest first.
        $this->assertSame(range(12, 1, -1), array_map(fn ($p) => (int) substr($p['sku'], 4), $large['data']));
        $this->assertSame('BXG title 12', $large['data'][0]['pageTitle']);
        $this->assertSame([['id' => $large['data'][0]['categoryIds'][0]['id'], 'name' => 'Search category']], $large['data'][0]['categoryIds']);
        $this->assertSame($smallQueries, $largeQueries, 'products-filter must not run a query per product.');
    }

    // ---------------------------------------------------------------

    /** A dashboard GET action called directly: [response body, tenant queries]. */
    private function dashboardGet(string $controller, string $action, string $uri): array
    {
        $request = Request::create($uri, 'GET');
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);
        $this->app->forgetScopedInstances();

        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        $response = app($controller)->{$action}($request);
        $queries = count(DB::connection('tenant')->getQueryLog());
        DB::connection('tenant')->disableQueryLog();

        $this->assertSame(200, $response->status(), $response->getContent());

        return [$response->getData(true), $queries];
    }

    /** Customers "Ahmed {n}" with addresses, billing records and orders (one current, one past, one draft). */
    private function seedSearchCustomers(int $from, int $to): void
    {
        DB::table('customers')->insertOrIgnore([
            'id' => 900, 'store_id' => self::STORE_ID, 'first_name' => 'Zara', 'last_name' => 'Other', 'email' => 'zara@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customers')->insertOrIgnore([
            'id' => 901, 'store_id' => self::STORE_ID, 'first_name' => 'Ahmed', 'last_name' => 'Guest', 'email' => 'guest-ahmed@example.test',
            'user_type' => 'guest', 'created_at' => now(), 'updated_at' => now(),
        ]);
        for ($n = $from; $n <= $to; $n++) {
            $customerId = DB::table('customers')->insertGetId([
                'store_id' => self::STORE_ID, 'first_name' => 'Ahmed', 'last_name' => (string) $n, 'email' => "ahmed{$n}@example.test",
                'phone' => "555-000{$n}", 'city' => 'Lahore', 'country' => 'PK', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('customer_addresses')->insert([
                'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'first_name' => 'Ahmed', 'last_name' => (string) $n,
                'address_line_1' => "{$n} Mall Road", 'city' => 'Lahore', 'country' => 'PK', 'is_default' => true, 'type' => 'Residential',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (['Awaiting Fulfillment' => false, 'Completed' => false, 'Incomplete' => true] as $status => $draft) {
                $billingId = DB::table('billing_information')->insertGetId([
                    'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'first_name' => 'Ahmed', 'last_name' => (string) $n,
                    'email' => "ahmed{$n}@example.test", 'address_line_1' => "{$n} Mall Road", 'city' => 'Lahore', 'country' => 'PK',
                    'payment_method' => 'bank_deposit', 'shipping_method' => 'flat_rate',
                    'shipping_data' => json_encode(['display_name' => 'Flat rate']), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $orderId = DB::table('orders')->insertGetId([
                    'store_id' => self::STORE_ID, 'order_number' => $draft ? null : (string) (5000 + $n * 10 + ($status === 'Completed' ? 1 : 0)),
                    'is_draft' => $draft, 'status' => $status, 'customer_id' => $customerId, 'billing_information_id' => $billingId,
                    'total_amount' => 45, 'shipping_cost' => 5, 'coupon_code' => $status === 'Completed' ? 'SAVE5' : null,
                    'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1, 'email_invoice' => true,
                    'billing_address' => json_encode(['firstName' => 'Ahmed', 'lastName' => (string) $n]),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('payments')->insert(['order_id' => $orderId, 'amount' => 45, 'payment_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('order_notes')->insert(['order_id' => $orderId, 'note' => "Note {$n}", 'created_at' => now(), 'updated_at' => now()]);
                DB::table('shipments')->insert(['store_id' => self::STORE_ID, 'order_id' => $orderId, 'shipped_to' => "Ahmed {$n}", 'tracking_number' => "TRK{$n}", 'created_at' => now(), 'updated_at' => now()]);
                for ($line = 1; $line <= 2; $line++) {
                    $productId = DB::table('products')->insertGetId([
                        'store_id' => self::STORE_ID, 'name' => "Customer product {$orderId}-{$line}", 'sku' => "CP-{$orderId}-{$line}",
                        'price' => 20, 'current_stock' => 5, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('product_contents')->insert(['product_id' => $productId, 'description' => 'Description', 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('product_seo')->insert(['product_id' => $productId, 'page_title' => 'Title', 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('product_identifiers')->insert(['product_id' => $productId, 'mpn' => 'MPN', 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('product_images')->insert(['product_id' => $productId, 'path' => "products/{$productId}.jpg", 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
                    DB::table('order_items')->insert([
                        'store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $productId, 'quantity' => 1,
                        'price' => 20, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    /** Products "BXG widget {n}" (SKU BXG-{n}) with brand, category, images and SEO, plus non-matching ones. */
    private function seedSearchProducts(int $from, int $to): void
    {
        $brandId = DB::table('brands')->where('name', 'Search brand')->value('id')
            ?? DB::table('brands')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Search brand', 'created_at' => now(), 'updated_at' => now()]);
        $categoryId = DB::table('categories')->where('name', 'Search category')->value('id')
            ?? DB::table('categories')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Search category', 'created_at' => now(), 'updated_at' => now()]);
        for ($n = $from; $n <= $to; $n++) {
            $productId = DB::table('products')->insertGetId([
                'store_id' => self::STORE_ID, 'name' => "BXG widget {$n}", 'sku' => "BXG-{$n}", 'slug' => "bxg-widget-{$n}",
                'price' => 10 + $n, 'msrp' => 30, 'brand_id' => $brandId, 'category_id' => $categoryId, 'current_stock' => 5,
                'allow_purchase' => 1, 'dimensions' => json_encode(['weight' => 2, 'width' => 3, 'height' => 4, 'depth' => 5]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('category_product')->insert(['category_id' => $categoryId, 'product_id' => $productId]);
            DB::table('product_images')->insert(['product_id' => $productId, 'path' => "products/bxg-{$n}.jpg", 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_seo')->insert(['product_id' => $productId, 'page_title' => "BXG title {$n}", 'product_url' => "/bxg-{$n}", 'meta_description' => 'Meta', 'created_at' => now(), 'updated_at' => now()]);
        }
        // Not listed: out of stock, not purchasable, not matching.
        DB::table('products')->insert([
            ['store_id' => self::STORE_ID, 'name' => "BXG empty {$to}", 'sku' => "NO-A-{$to}", 'slug' => null, 'price' => 1, 'msrp' => null, 'brand_id' => null, 'category_id' => null, 'current_stock' => 0, 'allow_purchase' => 1, 'dimensions' => null, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => self::STORE_ID, 'name' => "BXG hidden {$to}", 'sku' => "NO-B-{$to}", 'slug' => null, 'price' => 1, 'msrp' => null, 'brand_id' => null, 'category_id' => null, 'current_stock' => 5, 'allow_purchase' => 0, 'dimensions' => null, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => self::STORE_ID, 'name' => "Other {$to}", 'sku' => "NO-C-{$to}", 'slug' => null, 'price' => 1, 'msrp' => null, 'brand_id' => null, 'category_id' => null, 'current_stock' => 5, 'allow_purchase' => 1, 'dimensions' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    /** list-orders as the dashboard calls it: [response body, tenant queries]. */
    private function listOrders(string $query = ''): array
    {
        $request = Request::create('/api/dashboard/orders/list-orders?perPage=20' . $query, 'GET');
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);
        $this->app->forgetScopedInstances();

        $queries = 0;
        DB::connection('tenant')->flushQueryLog();
        DB::connection('tenant')->enableQueryLog();
        $response = app(OrderController::class)->index($request);
        $queries = count(DB::connection('tenant')->getQueryLog());
        DB::connection('tenant')->disableQueryLog();

        $this->assertSame(200, $response->status(), $response->getContent());

        return [$response->getData(true), $queries];
    }

    /** Placed orders paid offline, each with a customer, payment and three catalog products. */
    private function seedListOrders(array $orderNumbers): void
    {
        DB::table('store_payment_methods')->updateOrInsert(['store_id' => self::STORE_ID, 'method_code' => 'bank_deposit'], [
            'category' => 'offline', 'display_name' => 'Wire transfer', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $brandId = DB::table('brands')->insertGetId(['store_id' => self::STORE_ID, 'name' => 'Brand ' . $orderNumbers[0], 'created_at' => now(), 'updated_at' => now()]);
        foreach ($orderNumbers as $number) {
            $customerId = DB::table('customers')->insertGetId([
                'store_id' => self::STORE_ID, 'first_name' => 'List', 'last_name' => 'Customer ' . $number,
                'email' => "list{$number}@example.test", 'created_at' => now(), 'updated_at' => now(),
            ]);
            $billingId = DB::table('billing_information')->insertGetId([
                'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'first_name' => 'List', 'last_name' => 'Customer',
                'email' => "list{$number}@example.test", 'address_line_1' => '1 List Street', 'city' => 'London', 'country' => 'GB',
                'payment_method' => 'bank_deposit', 'shipping_method' => 'flat_rate',
                'shipping_data' => json_encode(['display_name' => 'Flat rate', 'label' => 'Flat rate']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $orderId = DB::table('orders')->insertGetId([
                'store_id' => self::STORE_ID, 'order_number' => $number, 'is_draft' => false, 'status' => 'Awaiting Fulfillment',
                'customer_id' => $customerId, 'billing_information_id' => $billingId, 'total_amount' => 75, 'shipping_cost' => 5,
                'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1, 'email_invoice' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('payments')->insert(['order_id' => $orderId, 'amount' => 75, 'payment_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('order_notes')->insert(['order_id' => $orderId, 'note' => 'Note ' . $number, 'created_at' => now(), 'updated_at' => now()]);
            for ($line = 1; $line <= 3; $line++) {
                $productId = DB::table('products')->insertGetId([
                    'store_id' => self::STORE_ID, 'name' => "List product {$number}-{$line}", 'sku' => "LP-{$number}-{$line}",
                    'price' => 20, 'brand_id' => $brandId, 'current_stock' => 5, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('product_contents')->insert(['product_id' => $productId, 'description' => 'Description', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('product_seo')->insert(['product_id' => $productId, 'page_title' => 'Title', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('product_identifiers')->insert(['product_id' => $productId, 'mpn' => 'MPN', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('product_images')->insert(['product_id' => $productId, 'path' => "products/{$productId}.jpg", 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('order_items')->insert([
                    'store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $productId, 'quantity' => 1,
                    'price' => 20, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /** Every key path of a decoded JSON response (list indexes collapsed to "*"). */
    private static function keyPaths(mixed $value, string $prefix = ''): array
    {
        if (!is_array($value)) {
            return [$prefix . ':' . get_debug_type($value)];
        }
        if ($value === []) {
            return [$prefix . ':[]'];
        }
        $paths = [];
        foreach ($value as $key => $child) {
            $path = $prefix . '.' . (array_is_list($value) ? '*' : $key);
            $paths = array_merge($paths, self::keyPaths($child, $path));
        }

        return array_values(array_unique($paths));
    }

    /** OrderResource of one order as JSON (nested resources resolved), as order detail returns it. */
    private function orderDetail(int $orderId): array
    {
        return json_decode((new \App\Http\Resources\OrderResource(Order::with('billingInformation')->findOrFail($orderId)))->toJson(), true);
    }

    private function offerOfflineMethod(string $code, string $displayName): void
    {
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => $code, 'category' => 'offline',
            'display_name' => $displayName, 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode(['payment_information' => 'Instructions.']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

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
