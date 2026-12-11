<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\StoreSettingController;
use App\Http\Middleware\EnsureStorePurchasingAllowed;
use App\Mail\StoreMailable;
use App\Services\ProductReviewRequestService;
use App\Services\StoreMiscellaneousSettings;
use App\Services\TransactionalEmailService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Settings > Store settings > Miscellaneous (BigCommerce-style): admin
 * email, forwarded invoices, SMTP server, allow purchasing, review emails
 * and review rate limiting. sqlite in-memory tenant database.
 */
class MiscellaneousStoreSettingsTest extends TestCase
{
    private const STORE_ID = 10;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mail.admin_notification_address' => 'platform@example.com',
            'mail.from.address' => 'noreply@platform.test',
            'mail.default' => 'array',
        ]);
        DB::purge('central');
        DB::purge('tenant');

        $tenant = Schema::connection('tenant');
        $tenant->create('store_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            foreach (['website', 'display', 'dateTimezone', 'miscellaneous', 'search', 'securityPrivacy', 'urlStructure'] as $column) {
                $t->json($column)->nullable();
            }
            $t->timestamps();
        });
        $tenant->create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('billing_information_id')->nullable();
            $t->string('order_number')->nullable();
            $t->string('status')->nullable();
            $t->string('user_type')->nullable();
            $t->string('email')->nullable();
            $t->boolean('is_draft')->default(false);
            $t->decimal('total_amount', 12, 2)->default(0);
            $t->timestamp('shipped_at')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        $tenant->create('order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->decimal('price', 12, 2)->default(0);
            $t->integer('quantity')->default(1);
            $t->timestamps();
        });
        $tenant->create('products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('name')->nullable();
            $t->string('sku')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        $tenant->create('product_seo', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->string('product_url')->nullable();
            $t->timestamps();
        });
        $tenant->create('product_images', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->string('image_url')->nullable();
            $t->timestamps();
        });
        $tenant->create('billing_information', function (Blueprint $t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
        });
        $tenant->create('customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('email')->nullable();
            $t->boolean('receive_review_emails')->default(true);
            $t->timestamps();
        });
        $tenant->create('order_timelines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('event_type');
            $t->string('title')->nullable();
            $t->json('details')->nullable();
            $t->string('icon')->nullable();
            $t->timestamps();
        });

        $tenant->create('logos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('logo_url')->nullable();
            $t->timestamps();
        });
        $tenant->create('payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->timestamps();
        });

        Schema::connection('central')->create('stores', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('base_url')->nullable();
            $t->unsignedBigInteger('legacy_store_id')->nullable();
        });
        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'name' => 'Newtown Space', 'base_url' => 'newtown.test', 'legacy_store_id' => self::STORE_ID,
        ]);

        request()->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE_ID, 'name' => 'Newtown Space']);
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('central');
        parent::tearDown();
    }

    private function saveMiscellaneous(array $miscellaneous): void
    {
        DB::connection('tenant')->table('store_settings')->updateOrInsert(
            ['store_id' => self::STORE_ID],
            ['miscellaneous' => json_encode($miscellaneous)]
        );
        app(StoreMiscellaneousSettings::class)->forget(self::STORE_ID);
    }

    private function settings(): StoreMiscellaneousSettings
    {
        return app(StoreMiscellaneousSettings::class);
    }

    // ------------------------------------------------------------------
    // Administrator's Email and forwarded invoices
    // ------------------------------------------------------------------

    public function test_admin_copy_goes_to_the_administrator_email_when_set(): void
    {
        $this->saveMiscellaneous(['administratorEmail' => 'admin@store.test']);

        $this->assertSame('admin@store.test', $this->settings()->adminNotificationEmail(self::STORE_ID));
    }

    public function test_admin_copy_falls_back_to_the_platform_address_when_not_set(): void
    {
        $this->assertSame('platform@example.com', $this->settings()->adminNotificationEmail(self::STORE_ID));

        $this->saveMiscellaneous(['administratorEmail' => 'not-an-email']);
        $this->assertSame('platform@example.com', $this->settings()->adminNotificationEmail(self::STORE_ID));
    }

    public function test_forwarded_invoice_recipients_only_when_on(): void
    {
        $this->saveMiscellaneous([
            'forwardOrderInvoices'  => false,
            'invoiceEmailRecipient' => 'a@store.test, b@store.test',
        ]);
        $this->assertSame([], $this->settings()->invoiceForwardRecipients(self::STORE_ID));

        $this->saveMiscellaneous([
            'forwardOrderInvoices'  => true,
            'invoiceEmailRecipient' => 'a@store.test, A@store.test; b@store.test',
        ]);
        $this->assertSame(['a@store.test', 'b@store.test'], $this->settings()->invoiceForwardRecipients(self::STORE_ID));
    }

    public function test_forwarded_recipients_get_the_pdf_invoice(): void
    {
        Mail::fake();
        $this->seedCatalog();
        $this->order(1, 'Awaiting Fulfillment', now()->toDateTimeString());
        $this->saveMiscellaneous([
            'forwardOrderInvoices'  => true,
            'invoiceEmailRecipient' => 'a@store.test, b@store.test',
        ]);

        $sent = app(\App\Services\OrderInvoiceForwarder::class)
            ->forward(\App\Models\Order::find(1), self::STORE_ID);

        $this->assertSame(['a@store.test', 'b@store.test'], $sent);
        Mail::assertSent(\App\Mail\PaymentInvoiceMail::class, 2);
        Mail::assertSent(\App\Mail\PaymentInvoiceMail::class, fn ($mail) => $mail->hasTo('a@store.test')
            && str_contains($mail->pdf->output(), '%PDF'));
    }

    public function test_no_invoice_is_forwarded_when_off(): void
    {
        Mail::fake();
        $this->seedCatalog();
        $this->order(1, 'Awaiting Fulfillment', now()->toDateTimeString());
        $this->saveMiscellaneous(['forwardOrderInvoices' => false, 'invoiceEmailRecipient' => 'a@store.test']);

        app(\App\Services\OrderInvoiceForwarder::class)->forward(\App\Models\Order::find(1), self::STORE_ID);

        Mail::assertNothingSent();
    }

    public function test_review_admin_email_renders(): void
    {
        $this->seedCatalog();
        $review = new \App\Models\Review([
            'product_id' => 1, 'rating' => 3, 'name' => 'Shehrose', 'email' => 's@example.com',
            'subject' => 'testing', 'comment' => 'Nice part', 'store_id' => self::STORE_ID,
        ]);

        $mail = new \App\Mail\ReviewSubmittedAdminMail($review, self::STORE_ID);
        $html = $mail->render();

        $this->assertStringContainsString('New Product Review', $html);
        $this->assertStringContainsString('Brake Pad', $html);
        $this->assertStringContainsString('https://newtown.test/brake-pad/', $html);
        $this->assertStringContainsString('Nice part', $html);
    }

    // ------------------------------------------------------------------
    // Saving through the dashboard API
    // ------------------------------------------------------------------

    private function save(array $miscellaneous): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/', 'POST', ['miscellaneous' => $miscellaneous]);
        $this->app->instance('request', $request);
        $request->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE_ID]);

        try {
            return app(StoreSettingController::class)->store($request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        }
    }

    public function test_smtp_password_is_encrypted_kept_and_never_returned(): void
    {
        $response = $this->save([
            'smtpServerOption' => 'custom',
            'smtpHostname'     => 'smtp.store.test',
            'smtpUsername'     => 'mailer@store.test',
            'smtpPassword'     => 's3cret',
            'smtpPort'         => 587,
            'administratorEmail' => 'admin@store.test',
        ]);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $data = $response->getData(true)['data']['miscellaneous'];
        $this->assertArrayNotHasKey('smtpPassword', $data);
        $this->assertArrayNotHasKey('smtpPasswordEncrypted', $data);
        $this->assertTrue($data['smtpPasswordSet']);

        $stored = json_decode(DB::connection('tenant')->table('store_settings')->value('miscellaneous'), true);
        $this->assertArrayNotHasKey('smtpPassword', $stored);
        $this->assertStringNotContainsString('s3cret', json_encode($stored));

        // Saving again without a password keeps the saved one.
        $this->save([
            'smtpServerOption' => 'custom',
            'smtpHostname'     => 'smtp2.store.test',
            'smtpUsername'     => 'mailer@store.test',
            'smtpPasswordSet'  => true,
            'administratorEmail' => 'admin@store.test',
        ]);
        $config = $this->settings()->smtpMailerConfig(self::STORE_ID);
        $this->assertSame('smtp2.store.test', $config['host']);
        $this->assertSame('s3cret', $config['password']);
        $this->assertSame(587, $config['port']);
    }

    public function test_default_mail_settings_use_no_store_mailer(): void
    {
        $this->saveMiscellaneous(['smtpServerOption' => 'default', 'smtpHostname' => 'smtp.store.test']);

        $this->assertNull($this->settings()->smtpMailerConfig(self::STORE_ID));
    }

    public function test_invalid_settings_are_rejected(): void
    {
        $this->assertSame(422, $this->save(['forwardOrderInvoices' => true, 'invoiceEmailRecipient' => ''])->getStatusCode());
        $this->assertSame(422, $this->save(['invoiceEmailRecipient' => 'ok@store.test, nope'])->getStatusCode());
        $this->assertSame(422, $this->save(['smtpServerOption' => 'custom', 'smtpHostname' => ''])->getStatusCode());
        $this->assertSame(422, $this->save(['administratorEmail' => ''])->getStatusCode());
    }

    public function test_storefront_settings_have_no_smtp_details(): void
    {
        $this->saveMiscellaneous([
            'allowPurchasing' => true,
            'smtpHostname' => 'smtp.store.test',
            'smtpUsername' => 'mailer@store.test',
            'smtpPasswordEncrypted' => 'x',
        ]);

        $data = app(StoreSettingController::class)->publicIndex()->getData(true)['data'][0]['miscellaneous'];

        $this->assertTrue($data['allowPurchasing']);
        $this->assertArrayNotHasKey('smtpHostname', $data);
        $this->assertArrayNotHasKey('smtpUsername', $data);
        $this->assertArrayNotHasKey('smtpPasswordEncrypted', $data);
    }

    // ------------------------------------------------------------------
    // SMTP server routing
    // ------------------------------------------------------------------

    public function test_a_failing_store_smtp_server_falls_back_to_the_default_mailer(): void
    {
        $this->saveMiscellaneous([
            'smtpServerOption' => 'custom',
            'smtpHostname'     => '127.0.0.1',
            'smtpPort'         => 1,
        ]);

        $mailable = new class extends StoreMailable {
            public int $storeId = MiscellaneousStoreSettingsTest::STORE_ID_PUBLIC;

            public function build()
            {
                return $this->subject('Hello')->html('<p>Hello</p>');
            }
        };

        Mail::to('customer@example.com')->send($mailable);

        $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame('customer@example.com', $sent[0]->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public const STORE_ID_PUBLIC = self::STORE_ID;

    // ------------------------------------------------------------------
    // Allow purchasing
    // ------------------------------------------------------------------

    public function test_purchasing_is_blocked_only_when_turned_off(): void
    {
        $middleware = new EnsureStorePurchasingAllowed();
        $next = fn () => response()->json(['status' => true]);

        $this->assertSame(200, $middleware->handle(request(), $next)->getStatusCode(), 'allowed by default');

        $this->saveMiscellaneous(['allowPurchasing' => false]);
        $response = $middleware->handle(request(), $next);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['purchasingDisabled']);

        $this->saveMiscellaneous(['allowPurchasing' => true]);
        $this->assertSame(200, $middleware->handle(request(), $next)->getStatusCode());
    }

    // ------------------------------------------------------------------
    // Review rate limiting
    // ------------------------------------------------------------------

    public function test_review_rate_limit_reads_the_settings(): void
    {
        $this->assertNull($this->settings()->reviewRateLimit(self::STORE_ID));

        $this->saveMiscellaneous(['enableThrottler' => true, 'throttleReviewsPerPeriod' => '2', 'throttlePeriodValue' => '30', 'throttlePeriodUnit' => 'minutes']);
        $this->assertSame(['maxReviews' => 2, 'minutes' => 30], $this->settings()->reviewRateLimit(self::STORE_ID));

        $this->saveMiscellaneous(['enableThrottler' => 'false', 'throttleReviewsPerPeriod' => '2']);
        $this->assertNull($this->settings()->reviewRateLimit(self::STORE_ID));
    }

    // ------------------------------------------------------------------
    // Product review emails
    // ------------------------------------------------------------------

    private array $reviewEmails = [];

    private function fakeEmailService(bool $enabled = true): void
    {
        $service = Mockery::mock(TransactionalEmailService::class);
        $service->shouldReceive('isEnabled')->andReturn($enabled);
        $service->shouldReceive('storeContext')->andReturn(['store' => ['name' => 'Newtown Space']]);
        $service->shouldReceive('sendTemplateOnly')->andReturnUsing(function ($storeId, $key, $to, $context) {
            $this->reviewEmails[] = ['key' => $key, 'to' => $to, 'context' => $context()];

            return true;
        });
        $this->app->instance(TransactionalEmailService::class, $service);
    }

    private function order(int $id, string $status, string $statusChangedAt, array $overrides = []): void
    {
        $db = DB::connection('tenant');
        $db->table('billing_information')->insert(['id' => $id, 'first_name' => 'Ali', 'last_name' => 'Khan', 'email' => "buyer{$id}@example.com"]);
        $db->table('orders')->insert($overrides + [
            'id' => $id, 'store_id' => self::STORE_ID, 'order_number' => (string) (100 + $id), 'status' => $status,
            'billing_information_id' => $id, 'customer_id' => 1, 'user_id' => 1, 'user_type' => null,
            'created_at' => $statusChangedAt, 'updated_at' => $statusChangedAt,
        ]);
        $db->table('order_items')->insert(['order_id' => $id, 'product_id' => 1, 'store_id' => self::STORE_ID, 'price' => 10, 'quantity' => 1]);
        $db->table('order_timelines')->insert([
            'order_id' => $id, 'store_id' => self::STORE_ID, 'event_type' => 'status_changed',
            'details' => json_encode(['previous_status' => 'Awaiting Shipment', 'new_status' => $status]),
            'created_at' => $statusChangedAt, 'updated_at' => $statusChangedAt,
        ]);
    }

    private function seedCatalog(): void
    {
        $db = DB::connection('tenant');
        $db->table('customers')->insert(['id' => 1, 'store_id' => self::STORE_ID, 'first_name' => 'Ali', 'email' => 'ali@example.com', 'receive_review_emails' => true]);
        $db->table('products')->insert(['id' => 1, 'store_id' => self::STORE_ID, 'name' => 'Brake Pad', 'sku' => 'BP-1']);
        $db->table('product_seo')->insert(['product_id' => 1, 'product_url' => '/brake-pad/']);
    }

    public function test_review_request_is_sent_once_after_the_configured_days(): void
    {
        $this->seedCatalog();
        $this->saveMiscellaneous(['reviewEmailDays' => '7', 'sendReviewEmailToGuests' => false]);
        $this->fakeEmailService();

        $this->order(1, 'Shipped', now()->subDays(8)->toDateTimeString());     // due
        $this->order(2, 'Completed', now()->subDays(2)->toDateTimeString());   // not yet
        $this->order(3, 'Shipped', now()->subDays(30)->toDateTimeString());    // before the window
        $this->order(4, 'Shipped', now()->subDays(8)->toDateTimeString(), ['user_type' => 'guest', 'customer_id' => null, 'user_id' => null]);
        $this->order(5, 'Awaiting Shipment', now()->subDays(8)->toDateTimeString());

        $result = app(ProductReviewRequestService::class)->sendDueForStore(self::STORE_ID);

        $this->assertSame(1, $result['sent']);
        $this->assertCount(1, $this->reviewEmails);
        $this->assertSame('product_review_request', $this->reviewEmails[0]['key']);
        $this->assertSame('buyer1@example.com', $this->reviewEmails[0]['to']);
        $this->assertSame('https://newtown.test/brake-pad/', $this->reviewEmails[0]['context']['order']['items'][0]['review_url']);
        $this->assertSame('Brake Pad', $this->reviewEmails[0]['context']['order']['items'][0]['name']);
        $this->assertTrue(DB::connection('tenant')->table('order_timelines')
            ->where('order_id', 1)->where('event_type', 'review_request_sent')->exists());

        // Never sent twice.
        app(ProductReviewRequestService::class)->sendDueForStore(self::STORE_ID);
        $this->assertCount(1, $this->reviewEmails);
    }

    public function test_guest_orders_get_review_requests_only_when_enabled(): void
    {
        $this->seedCatalog();
        $this->saveMiscellaneous(['reviewEmailDays' => '7', 'sendReviewEmailToGuests' => true]);
        $this->fakeEmailService();

        $this->order(4, 'Shipped', now()->subDays(8)->toDateTimeString(), ['user_type' => 'guest', 'customer_id' => null, 'user_id' => null]);

        app(ProductReviewRequestService::class)->sendDueForStore(self::STORE_ID);

        $this->assertCount(1, $this->reviewEmails);
        $this->assertSame('buyer4@example.com', $this->reviewEmails[0]['to']);
    }

    public function test_no_review_requests_when_off_or_template_disabled(): void
    {
        $this->seedCatalog();
        $this->order(1, 'Shipped', now()->subDays(8)->toDateTimeString());

        $this->fakeEmailService();
        $this->saveMiscellaneous(['reviewEmailDays' => '']);
        $this->assertFalse(app(ProductReviewRequestService::class)->sendDueForStore(self::STORE_ID)['enabled']);

        $this->fakeEmailService(false);
        $this->saveMiscellaneous(['reviewEmailDays' => '7']);
        $this->assertFalse(app(ProductReviewRequestService::class)->sendDueForStore(self::STORE_ID)['enabled']);

        $this->assertCount(0, $this->reviewEmails);
    }

    public function test_customers_who_opted_out_get_no_review_request(): void
    {
        $this->seedCatalog();
        DB::connection('tenant')->table('customers')->where('id', 1)->update(['receive_review_emails' => false]);
        $this->saveMiscellaneous(['reviewEmailDays' => '7']);
        $this->fakeEmailService();
        $this->order(1, 'Shipped', now()->subDays(8)->toDateTimeString());

        app(ProductReviewRequestService::class)->sendDueForStore(self::STORE_ID);

        $this->assertCount(0, $this->reviewEmails);
    }
}
