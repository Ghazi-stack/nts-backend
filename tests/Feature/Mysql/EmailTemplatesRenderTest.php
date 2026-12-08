<?php

namespace Tests\Feature\Mysql;

use App\Mail\AbandonedCartEmail;
use App\Mail\AbandonedCartMail;
use App\Mail\AdminForgotPasswordMail;
use App\Mail\BulkInquiryMail;
use App\Mail\ContactRequestMail;
use App\Mail\GuestAccountMail;
use App\Mail\MagicLinkMail;
use App\Mail\NewsletterSubscribedMail;
use App\Mail\OrderPlacedMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Mail\PasswordResetSuccessMail;
use App\Mail\PaymentInvoiceMail;
use App\Mail\ResetPasswordMail;
use App\Mail\ShipmentReadyMail;
use App\Mail\ShipmentTrackingMail;
use App\Mail\StoreAccessMail;
use App\Mail\TransactionalTemplatedMail;
use App\Mail\TwoFactorOtpMail;
use App\Mail\UserRegistrationMail;
use App\Mail\WelcomeLoginMail;
use App\Models\BulkInquiry;
use App\Models\ContactRequest;
use App\Models\Newsletter;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\CustomResetPasswordNotification;
use App\Services\TenantCredentialResolver;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Every default Blade email renders with the data its mailable passes,
 * for complete data and for orders without optional data (no billing
 * record, items, shipment or currency), in several currencies. No store
 * dashboard template exists here, so each mailable uses its Blade view.
 *
 * @group mysql
 */
class EmailTemplatesRenderTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID,
            'name' => 'Smart Deals', 'base_url' => 'https://shop.example.test/', 'provisioning_status' => 'active',
            'tenant_database' => DB::connection('tenant')->getDatabaseName(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn(DB::connection('central')->table('stores')->first());
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        foreach ([
            ['USD', '$', 'left', 2, '.', ','],
            ['EUR', '€', 'right', 2, ',', '.'],
            ['JPY', '¥', 'left', 0, '.', ','],
        ] as [$code, $symbol, $location, $decimals, $decimalToken, $thousandsToken]) {
            DB::table('currencies')->insert([
                'store_id' => self::STORE_ID, 'code' => $code, 'name' => $code, 'symbol' => $symbol,
                'symbol_location' => $location, 'decimal_token' => $decimalToken, 'thousands_token' => $thousandsToken,
                'exchange_rate' => 1, 'decimal_places' => $decimals, 'enabled' => true,
                'is_default' => $code === 'USD', 'is_transactional' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->userId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Grace Hopper', 'email' => 'grace@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function currencies(): array
    {
        return [
            'USD' => ['USD', '$', '$1,234.50', '$10.00'],
            'EUR' => ['EUR', '€', '1.234,50€', '10,00€'],
            'JPY (no decimals)' => ['JPY', '¥', '¥1,235', '¥10'],
        ];
    }

    /** @dataProvider currencies */
    public function test_order_emails_render_amounts_in_the_order_currency(string $code, string $symbol, string $total, string $shipping): void
    {
        $order = $this->order(['currency_code' => $code, 'currency_symbol' => $symbol]);

        $placed = $this->render(new OrderPlacedMail($order, $order->customer, self::STORE_ID));
        $status = $this->render(new OrderStatusUpdatedMail($order, 'Shipped', self::STORE_ID, $this->shipment($order)));
        $invoice = $this->render(new PaymentInvoiceMail($order, $this->pdf(), null, self::STORE_ID));

        foreach ([$placed, $status, $invoice] as $html) {
            $this->assertStringContainsString($total, $html);
        }
        $this->assertStringContainsString($shipping, $placed);
        $this->assertStringContainsString($shipping, $status);
        $this->assertStringContainsString('1001', $status);
        $this->assertStringContainsString('Shipped', $status);
        $this->assertStringContainsString('Widget', $placed);
        $this->assertStringContainsString('Widget', $invoice);
    }

    public function test_order_emails_render_without_optional_order_data(): void
    {
        // No billing record, items, comments, currency or shipment.
        $order = $this->order(['currency_code' => '', 'currency_symbol' => null, 'billing_information_id' => null], items: false);

        $placed = $this->render(new OrderPlacedMail($order, null, self::STORE_ID));
        $status = $this->render(new OrderStatusUpdatedMail($order, 'Awaiting Fulfillment', self::STORE_ID));
        $invoice = $this->render(new PaymentInvoiceMail($order, $this->pdf(), null, self::STORE_ID));

        $this->assertStringContainsString('$1,234.50', $placed);
        $this->assertStringContainsString('$1,234.50', $status);
        $this->assertStringContainsString('$1,234.50', $invoice);
        $this->assertStringContainsString('Hello Customer', $status);
    }

    public function test_the_status_email_renders_its_header_and_badge_instead_of_raw_php(): void
    {
        $order = $this->order(['currency_code' => 'USD', 'currency_symbol' => '$']);

        $html = $this->render(new OrderStatusUpdatedMail($order, 'Completed', self::STORE_ID));

        $this->assertStringNotContainsString('<?php', $html);
        $this->assertStringNotContainsString('$statusColors', $html);
        $this->assertStringContainsString('class="status-badge"', $html);
        $this->assertStringContainsString('https://shop.example.test', $html);
    }

    public function test_the_invoice_email_renders_its_header_and_payment_method_instead_of_raw_php(): void
    {
        $order = $this->order(['currency_code' => 'USD', 'currency_symbol' => '$']);

        $html = $this->render(new PaymentInvoiceMail($order, $this->pdf(), null, self::STORE_ID));

        $this->assertStringNotContainsString('<?php', $html);
        $this->assertStringNotContainsString('$paymentLabels', $html);
        $this->assertStringContainsString('Grace', $html);
    }

    public function test_shipment_emails_render(): void
    {
        $order = $this->order(['currency_code' => 'USD', 'currency_symbol' => '$']);
        $shipment = $this->shipment($order);

        $this->assertStringContainsString('1Z999', $this->render(new ShipmentReadyMail($shipment, self::STORE_ID)));
        $this->assertStringContainsString('1Z999', $this->render(new ShipmentTrackingMail($order, $shipment)));

        // A shipment of an order without a billing record.
        $bare = $this->order(['billing_information_id' => null], items: false);
        $this->assertStringContainsString('Hello', $this->render(new ShipmentReadyMail($this->shipment($bare), self::STORE_ID)));
    }

    public function test_account_and_customer_emails_render(): void
    {
        $user = User::on('tenant')->findOrFail($this->userId);

        $this->assertStringContainsString('https://shop.example.test/reset?x=1', $this->render(new WelcomeLoginMail('Grace Hopper', 'grace@example.test', 'https://shop.example.test/reset?x=1', self::STORE_ID)));
        $this->assertStringContainsString('https://shop.example.test/register', $this->render(new GuestAccountMail('Grace', 'grace@example.test', 'https://shop.example.test/register', self::STORE_ID)));
        $this->assertStringContainsString('https://shop.example.test/magic', $this->render(new MagicLinkMail($user, self::STORE_ID, 'https://shop.example.test/magic')));
        $this->assertStringContainsString('Grace Hopper', $this->render(new UserRegistrationMail($user, self::STORE_ID)));
        $this->assertStringContainsString('Grace Hopper', $this->render(new PasswordResetSuccessMail($user)));
        $this->assertStringContainsString('reset-password?token=tok123', $this->render(new ResetPasswordMail('tok123', self::STORE_ID)));
        // One cell per digit.
        $otp = $this->render(new TwoFactorOtpMail('482913', 'Grace', self::STORE_ID));
        $this->assertStringContainsString('Grace', $otp);
        $this->assertSame(6, preg_match_all('/>\s*[0-9]\s*</', $otp));
        $this->assertStringContainsString('Plain text body', $this->render(new TransactionalTemplatedMail('Subject', '<p>Html</p>', 'Plain text body', storeId: self::STORE_ID), text: true));
    }

    public function test_store_staff_emails_render(): void
    {
        $this->assertStringContainsString('https://admin.example.test/reset', $this->render(new AdminForgotPasswordMail('Admin', 'admin@example.test', 'https://admin.example.test/reset', self::STORE_ID)));
        $this->assertStringContainsString('https://admin.example.test/reset', $this->render(new StoreAccessMail('Admin', 'admin@example.test', 'https://admin.example.test/reset', self::STORE_ID)));
    }

    public function test_inquiry_contact_and_newsletter_emails_render(): void
    {
        $inquiry = new BulkInquiry(['store_id' => self::STORE_ID, 'full_name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'quantity' => 50, 'sku' => 'W-1', 'comments' => null]);
        $this->assertStringContainsString('Ada Lovelace', $this->render(new BulkInquiryMail($inquiry)));

        $contact = new ContactRequest(['store_id' => self::STORE_ID, 'full_name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'comments' => 'Hello']);
        $this->assertStringContainsString('Ada Lovelace', $this->render(new ContactRequestMail($contact)));

        $newsletter = new Newsletter(['store_id' => self::STORE_ID, 'email' => 'ada@example.test']);
        $newsletter->created_at = now();
        $this->assertStringContainsString('ada@example.test', $this->render(new NewsletterSubscribedMail($newsletter)));
        $this->assertStringContainsString('ada@example.test', $this->render(new NewsletterSubscribedMail($newsletter, true)));
    }

    public function test_abandoned_cart_emails_render(): void
    {
        $user = User::on('tenant')->findOrFail($this->userId);
        $items = [
            ['name' => 'Widget', 'sku' => 'W-1', 'quantity' => 2, 'thumbnail' => 'https://cdn.example.test/w.png'],
            ['name' => 'Gadget', 'sku' => '', 'quantity' => 1, 'thumbnail' => null],
        ];

        foreach (['1hr', '24hr', '48hr'] as $type) {
            $html = $this->render(new AbandonedCartEmail($user, $items, $type, 'https://shop.example.test/checkout', self::STORE_ID));
            $this->assertStringContainsString('Gadget', $html);
        }
        $this->assertStringContainsString('Widget', $this->render(new AbandonedCartMail($items, $user, self::STORE_ID, '24hr', 'https://shop.example.test/checkout')));
    }

    public function test_the_password_reset_notification_renders(): void
    {
        $user = User::on('tenant')->findOrFail($this->userId);

        $message = (new CustomResetPasswordNotification('tok123'))->toMail($user);
        $html = (string) $message->render();

        $this->assertStringContainsString('auth/reset-password?token=tok123', $html);
    }

    // ---------------------------------------------------------------

    private function render(Mailable $mailable, bool $text = false): string
    {
        if ($text) {
            $mailable->build();

            return view($mailable->textView, $mailable->buildViewData())->render();
        }

        return $mailable->render();
    }

    private function order(array $overrides = [], bool $items = true): Order
    {
        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => 'grace@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $billingId = DB::table('billing_information')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => 'grace@example.test', 'phone' => '555-0100', 'address_line_1' => '1 Test Street',
            'city' => 'London', 'state' => 'LDN', 'zip' => 'N1', 'country' => 'GB',
            'payment_method' => 'cash_on_delivery', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $orderId = DB::table('orders')->insertGetId(array_replace([
            'store_id' => self::STORE_ID, 'order_number' => (string) (1001 + DB::table('orders')->count()), 'is_draft' => false, 'status' => 'Awaiting Payment',
            'customer_id' => $customerId, 'billing_information_id' => $billingId,
            'total_amount' => 1234.5, 'shipping_cost' => 10, 'currency_code' => 'USD', 'currency_symbol' => '$',
            'exchange_rate' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], $overrides));
        if ($items) {
            $productId = DB::table('products')->insertGetId([
                'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 1224.5, 'current_stock' => 10,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('order_items')->insert([
                'store_id' => self::STORE_ID, 'order_id' => $orderId, 'product_id' => $productId, 'quantity' => 1,
                'price' => 1224.5, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return Order::with(['items.product.images', 'items.product.brand', 'billingInformation', 'customer'])->findOrFail($orderId);
    }

    /** The invoice PDF (the mailable attaches its output()). */
    private function pdf(): object
    {
        return new class {
            public function output(): string
            {
                return '%PDF-1.4 test';
            }
        };
    }

    private function shipment(Order $order): Shipment
    {
        $id = DB::table('shipments')->insertGetId([
            'order_id' => $order->id, 'store_id' => self::STORE_ID, 'shipped_to' => 'Grace Hopper',
            'date_shipped' => now()->toDateString(), 'shipping_method' => 'Ground', 'tracking_carrie' => 'UPS',
            'shipped_by' => 'Warehouse', 'tracking_number' => '1Z999', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Shipment::findOrFail($id);
    }
}
