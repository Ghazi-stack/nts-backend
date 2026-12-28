<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\GiftCertificateController;
use App\Http\Controllers\api\Admin\GiftCertificateSettingController;
use App\Http\Controllers\api\Web\OrderController;
use App\Mail\TransactionalTemplatedMail;
use App\Models\GiftCertificate;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\User;
use App\Services\StoreMailSender;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Automatic promotions and gift certificates through the real checkout on
 * MySQL: order-calculate, place-order, dashboard drafts, the gift certificate
 * settings, cart, purchase, activation, email and redemption, and the store
 * address as sender. USD only, so no currency API is called.
 *
 * @group mysql
 */
class MarketingIssuesTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const FLAT_ID = 41; // flat 10.00 per order
    private const DEST = ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'];
    private const HEADERS = ['X-Store-Hash' => 'store-abcdefghijkl', 'X-Session-ID' => 'marketing-session'];

    private int $currencyId;
    private int $widgetId; // 25.00
    private int $posterId; // 10.00
    private User $shopper;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'email' => 'sales@alpha.example', 'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $this->currencyId = DB::table('currencies')->insertGetId([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$', 'exchange_rate' => 1,
            'decimal_places' => 2, 'enabled' => true, 'is_default' => true, 'is_transactional' => true,
        ] + $stamps);
        $this->widgetId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25, 'weight' => 1, 'current_stock' => 50,
        ] + $stamps);
        $this->posterId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Poster', 'price' => 10, 'weight' => 1, 'current_stock' => 50,
        ] + $stamps);
        $zoneId = DB::table('shipping_zones')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => json_encode(['US']), 'is_active' => true, 'handling_fee_type' => 'none',
        ] + $stamps);
        DB::table('shipping_methods')->insert([
            'id' => self::FLAT_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate',
            'display_name' => 'Standard', 'is_active' => true, 'flat_rate_amount' => 10, 'flat_rate_type' => 'per_order',
        ] + $stamps);
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['startingOrderNumber' => '1001']),
        ] + $stamps);
        DB::table('store_payment_methods')->insert([
            'store_id' => self::STORE_ID, 'method_code' => 'cash_on_delivery', 'category' => 'offline',
            'display_name' => 'Cash on delivery', 'is_enabled' => true, 'is_configured' => true,
            'available_currencies' => json_encode(['*']), 'configuration' => json_encode([]),
        ] + $stamps);

        $customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
        ] + $stamps);
        $this->shopper = User::on('tenant')->findOrFail(DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
        ] + $stamps));
        Sanctum::actingAs($this->shopper);
    }

    // ------------------------------------------------------------ MKT-002 promotions

    public function test_checkout_without_promotions_is_priced_as_before(): void
    {
        $data = $this->calculate([[$this->widgetId, 2]]);
        $this->assertEquals(60, $data['amount']);
        $this->assertEquals(0, $data['promotionDiscount']);
        $this->assertSame([], $data['promotions']);

        $this->place([[$this->widgetId, 2]], 6000)->assertOk();
        $this->assertNull(DB::table('orders')->value('promotion_discount'));
    }

    public function test_an_automatic_promotion_lowers_the_total_and_is_saved_on_the_order(): void
    {
        $promotion = $this->promotion(['type' => 'order_subtotal', 'amount' => 40], ['type' => 'discount_subtotal', 'discountType' => 'percentage', 'value' => 10]);

        $this->assertEquals(35, $this->calculate([[$this->widgetId, 1]])['amount'], 'Below the minimum');
        $data = $this->calculate([[$this->widgetId, 2]]);
        $this->assertEquals(5, $data['promotionDiscount']);
        $this->assertEquals(55, $data['amount']);
        $this->assertSame($promotion->id, $data['promotions'][0]['id']);

        $this->place([[$this->widgetId, 2]], 5500)->assertOk()->assertJsonPath('status', true);
        $order = DB::table('orders')->first();
        $this->assertEquals(5, (float) $order->promotion_discount);
        $this->assertSame($promotion->id, (int) DB::table('order_promotions')->where('order_id', $order->id)->value('promotion_id'));
        $this->assertSame(1, $promotion->fresh()->redemptions);
    }

    public function test_inactive_scheduled_and_used_up_promotions_do_not_apply(): void
    {
        $rule = [['type' => 'none'], ['type' => 'discount_subtotal', 'discountType' => 'percentage', 'value' => 10]];
        $this->promotion(...[...$rule, ['status' => Promotion::STATUS_DISABLED]]);
        $this->promotion(...[...$rule, ['starts_at' => now()->addDays(3)]]);
        $this->promotion(...[...$rule, ['ends_at' => now()->subDays(3)]]);
        $this->promotion(...[...$rule, ['max_redemptions' => 1, 'redemptions' => 1]]);
        $this->promotion(...[...$rule, ['currency' => 'EUR']]);

        $this->assertEquals(0, $this->calculate([[$this->widgetId, 1]])['promotionDiscount']);
    }

    public function test_buy_one_get_one_discounts_only_the_second_product(): void
    {
        $filter = ['scope' => 'products', 'ids' => [$this->widgetId]];
        $this->promotion(
            ['type' => 'buys_products', 'minimum' => ['type' => 'quantity', 'value' => 1], 'products' => $filter],
            ['type' => 'discount_products', 'discountType' => 'percentage', 'value' => 100, 'quantity' => 1, 'includeConditionItems' => false, 'products' => $filter],
            [], 'unlimited'
        );

        $this->assertEquals(0, $this->calculate([[$this->widgetId, 1]])['promotionDiscount']);
        $this->assertEquals(25, $this->calculate([[$this->widgetId, 2]])['promotionDiscount']);
        $this->assertEquals(25, $this->calculate([[$this->widgetId, 3]])['promotionDiscount']);
        $this->assertEquals(50, $this->calculate([[$this->widgetId, 4], [$this->posterId, 1]])['promotionDiscount']);
    }

    public function test_free_shipping_and_tiers(): void
    {
        $this->promotion(['type' => 'order_subtotal', 'amount' => 50], ['type' => 'free_shipping']);
        $data = $this->calculate([[$this->widgetId, 2]]);
        $this->assertTrue($data['hasFreeShipping']);
        $this->assertEquals(10, $data['promotionShippingDiscount']);
        $this->assertEquals(50, $data['amount']);

        Promotion::query()->delete();
        $tier = fn ($amount, $percent) => ['condition' => ['type' => 'order_subtotal', 'amount' => $amount],
            'reward' => ['type' => 'discount_subtotal', 'discountType' => 'percentage', 'value' => $percent]];
        $this->savePromotion(['mode' => 'tiered', 'rules' => [$tier(20, 10), $tier(100, 20)]]);
        $this->assertEquals(2.5, $this->calculate([[$this->widgetId, 1]])['promotionDiscount']);
        $this->assertEquals(20, $this->calculate([[$this->widgetId, 4]])['promotionDiscount'], 'Only the highest tier');
    }

    public function test_priority_stop_and_not_combinable(): void
    {
        $off = fn ($value) => [['type' => 'none'], ['type' => 'discount_subtotal', 'discountType' => 'fixed', 'value' => $value]];
        $first = $this->promotion(...[...$off(3), ['priority' => 1]]);
        $this->promotion(...[...$off(4), ['priority' => 2]]);
        $this->assertEquals(7, $this->calculate([[$this->widgetId, 1]])['promotionDiscount']);

        $first->update(['stop_processing' => true]);
        $this->assertEquals(3, $this->calculate([[$this->widgetId, 1]])['promotionDiscount']);

        $first->update(['stop_processing' => false, 'can_combine' => false]);
        $this->assertEquals(3, $this->calculate([[$this->widgetId, 1]])['promotionDiscount']);
    }

    public function test_a_gift_is_added_to_the_order_free_and_takes_stock(): void
    {
        $this->promotion(['type' => 'order_subtotal', 'amount' => 20], ['type' => 'gift', 'productId' => $this->posterId, 'quantity' => 1]);
        $data = $this->calculate([[$this->widgetId, 1]]);
        $this->assertEquals(35, $data['amount']);
        $this->assertSame($this->posterId, $data['freeItems'][0]['productId']);

        $this->place([[$this->widgetId, 1]], 3500)->assertOk();
        $line = DB::table('order_items')->where('product_id', $this->posterId)->first();
        $this->assertNotNull($line);
        $this->assertEquals(0, (float) $line->price);
        $this->assertSame(49, (int) DB::table('products')->where('id', $this->posterId)->value('current_stock'));
    }

    public function test_the_coupon_is_taken_after_the_promotion(): void
    {
        $this->promotion(['type' => 'none'], ['type' => 'discount_subtotal', 'discountType' => 'percentage', 'value' => 20]);
        $couponId = DB::table('coupon_code')->insertGetId([
            'store_id' => self::STORE_ID, 'couponCode' => 'TEN', 'discountType' => 'percentage_discount',
            'discountAmount' => 10, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->calculate([[$this->widgetId, 4]], ['coupon' => ['id' => $couponId, 'couponCode' => 'TEN']]);
        // Independent (default): 10% of the original 100; + 10 shipping.
        $this->assertEquals(20, $data['promotionDiscount']);
        $this->assertEquals(80, $data['amount']);

        // Cumulative: 10% of the discounted 80.
        DB::table('promotion_settings')->insert([
            'store_id' => self::STORE_ID, 'calculate_cumulatively' => 1, 'calculate_independently' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $data = $this->calculate([[$this->widgetId, 4]], ['coupon' => ['id' => $couponId, 'couponCode' => 'TEN']]);
        $this->assertEquals(82, $data['amount']);
    }

    public function test_a_code_promotion_applies_once_per_customer(): void
    {
        $promotion = $this->promotion(['type' => 'none'], ['type' => 'discount_subtotal', 'discountType' => 'fixed', 'value' => 5], [
            'kind' => Promotion::KIND_COUPON, 'code' => 'FIVE', 'coupon' => ['mode' => 'single', 'code' => 'FIVE'], 'per_customer_limit' => 1,
        ]);
        DB::table('promotion_coupon_codes')->insert([
            'store_id' => self::STORE_ID, 'promotion_id' => $promotion->id, 'code' => 'FIVE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertEquals(0, $this->calculate([[$this->widgetId, 1]])['promotionDiscount'], 'Not without its code');
        $this->assertSame(['WRONG'], $this->calculate([[$this->widgetId, 1]], ['promotionCodes' => ['WRONG']])['invalidPromotionCodes']);
        $this->assertEquals(5, $this->calculate([[$this->widgetId, 1]], ['promotionCodes' => ['five']])['promotionDiscount']);
        $this->place([[$this->widgetId, 1]], 3000, ['promotionCodes' => ['FIVE']])->assertOk()->assertJsonPath('status', true);
        $this->assertEquals(0, $this->calculate([[$this->widgetId, 1]], ['promotionCodes' => ['FIVE']])['promotionDiscount'], 'Used once by this customer');
    }

    public function test_multi_address_orders_share_the_discount_and_the_certificate(): void
    {
        $this->promotion(['type' => 'none'], ['type' => 'discount_subtotal', 'discountType' => 'fixed', 'value' => 7]);
        GiftCertificate::create(['store_id' => self::STORE_ID, 'code' => 'MULTI', 'amount' => 10, 'balance' => 10, 'currency_code' => 'USD', 'status' => 'active']);
        $destination = fn (int $productId) => self::DEST + [
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'zip' => '93313', 'country' => 'US',
            'destination' => self::DEST, 'method_id' => self::FLAT_ID, 'shippingCost' => 10,
            'products' => [['product_id' => $productId, 'quantity' => 1]],
        ];
        $extra = ['isMultiAddress' => true, 'destinations' => [$destination($this->widgetId), $destination($this->posterId)], 'giftCertificateCodes' => ['MULTI']];
        // 25 + 10 + 20 shipping - 7 - 10.
        $this->assertEquals(38, $this->calculate([], $extra, false)['amount']);

        $this->place([], 3800, $extra, false)->assertOk()->assertJsonPath('status', true);
        // One order with a consignment per address, holding the whole charge.
        $orders = DB::table('orders')->get();
        $this->assertCount(1, $orders);
        $this->assertSame(2, DB::table('order_consignments')->where('order_id', $orders[0]->id)->count());
        $this->assertEquals(38, round($orders->sum('total_amount'), 2));
        $this->assertEquals(7, round($orders->sum('promotion_discount'), 2));
        $this->assertEquals(10, round($orders->sum('gift_certificate_amount'), 2));
        $this->assertEquals(0, (float) GiftCertificate::query()->value('balance'));
    }

    public function test_storefront_banners(): void
    {
        $this->promotion(['type' => 'order_subtotal', 'amount' => 60], ['type' => 'free_shipping'], [
            'banners' => [['type' => 'upsell', 'message' => 'Spend %%condition.remaining%% more', 'pages' => ['cart']]],
        ]);
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->widgetId, 'quantity' => 1,
            'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $response = $this->getJson('/api/web/promotions?page=cart', self::HEADERS)->assertOk();
        $this->assertStringContainsString('35', json_encode($response->json('data.banners')));
    }

    public function test_a_dashboard_draft_gets_the_promotion(): void
    {
        $this->promotion(['type' => 'none'], ['type' => 'discount_subtotal', 'discountType' => 'percentage', 'value' => 10]);
        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::on('tenant')->findOrFail($adminId), 'sanctum');
        $response = app(OrderController::class)->storeFromDashboard($this->request('POST', '/api/dashboard/orders/existing-customer', [
            'customerId' => $this->shopper->customer_id, 'isDraft' => true,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
            'products' => [['product_id' => $this->widgetId, 'quantity' => 2]],
            'method_id' => self::FLAT_ID, 'destination' => self::DEST,
            'shippingMethod' => ['provider' => 'flat_rate', 'cost' => 10, 'display_name' => 'Standard'],
            'billingInformation' => [
                'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
                'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            ],
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());
        $draft = DB::table('orders')->first();
        $this->assertEquals(5, (float) $draft->promotion_discount);
        $this->assertEquals(55, (float) $draft->total_amount);
        $this->assertSame(0, Promotion::query()->first()->redemptions, 'A draft does not use up a promotion.');
    }

    // ------------------------------------------------------------ MKT-003 / MKT-005 gift certificates

    public function test_a_certificate_is_bought_activated_when_paid_emailed_and_redeemed(): void
    {
        $this->enableCertificates();
        $itemId = $this->addToCart(50)->assertCreated()->json('data.items.0.id');

        $data = $this->calculate([], ['giftCertificateItemIds' => [$itemId]], false);
        $this->assertEquals(50, $data['amount']);
        $this->assertEquals(50, $data['giftCertificatePurchaseTotal']);

        $this->place([], 5000, ['giftCertificateItemIds' => [$itemId]], false)->assertOk()->assertJsonPath('status', true);
        $this->assertSame(0, DB::table('cart_gift_certificates')->count());
        $order = Order::query()->firstOrFail();
        $this->assertEquals(50, (float) $order->gift_certificate_purchases);
        $certificate = GiftCertificate::query()->firstOrFail();

        // Unpaid: not usable, not emailed. Paid: active and emailed once.
        $order->status = 'Awaiting Payment';
        $order->saveQuietly();
        $this->assertSame('pending', $certificate->status);
        Mail::assertNotSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('grace@example.test'));
        $order->update(['status' => 'Completed']);
        $certificate->refresh();
        $this->assertSame('active', $certificate->status);
        $order->update(['status' => 'Shipped']);
        $this->assertCount(1, Mail::sent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('grace@example.test')));
        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('grace@example.test')
            && str_contains($mail->htmlBody, '$50.00') && str_starts_with($mail->attachmentBag[0]['name'], 'gift-certificate.'));
        $this->assertStringContainsString($certificate->code, app(\App\Services\GiftCertificates\GiftCertificateTemplates::class)->render($certificate));

        // Partial redemption leaves the rest on the certificate.
        $data = $this->calculate([[$this->widgetId, 1]], ['giftCertificateCodes' => [strtolower($certificate->code)]]);
        $this->assertEquals(35, $data['giftCertificateAmount']);
        $this->assertEquals(0, $data['amount']);
        $this->assertEquals(15, $data['giftCertificates'][0]['balanceRemaining']);
        $this->place([[$this->widgetId, 1]], 0, ['giftCertificateCodes' => [$certificate->code],
            'paymentMethod' => 'Gift certificate', 'paymentMethodCode' => 'gift_certificate'])->assertOk()->assertJsonPath('status', true);
        $this->assertEquals(15, (float) $certificate->refresh()->balance);
        $second = DB::table('orders')->orderByDesc('id')->first();
        $this->assertSame('Awaiting Fulfillment', $second->status);
        $this->assertEquals(35, (float) $second->gift_certificate_amount);

        // The rest pays part of the next order; the remainder is charged.
        $this->assertEquals(20, $this->calculate([[$this->widgetId, 1]], ['giftCertificateCodes' => [$certificate->code]])['amount']);
        $this->place([[$this->widgetId, 1]], 2000, ['giftCertificateCodes' => [$certificate->code]])->assertOk()->assertJsonPath('status', true);
        $this->assertEquals(0, (float) $certificate->refresh()->balance);

        // Empty: refused, and the balance page says so.
        $this->calculateResponse([[$this->widgetId, 1]], ['giftCertificateCodes' => [$certificate->code]])
            ->assertStatus(422)->assertJsonPath('reason', 'gift_certificate_invalid');
        $this->postJson('/api/web/gift-certificates/check-balance', ['code' => $certificate->code], self::HEADERS)
            ->assertOk()->assertJsonPath('data.isUsable', false)->assertJsonPath('data.balance', 0);
    }

    public function test_the_gift_certificate_method_needs_a_total_of_zero(): void
    {
        $this->place([[$this->widgetId, 1]], 3500, ['paymentMethod' => 'Gift certificate', 'paymentMethodCode' => 'gift_certificate'])
            ->assertStatus(422);
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_unknown_disabled_expired_pending_and_other_currency_codes_are_refused(): void
    {
        $make = fn (string $code, array $extra) => GiftCertificate::create($extra + [
            'store_id' => self::STORE_ID, 'code' => $code, 'amount' => 20, 'balance' => 20, 'currency_code' => 'USD', 'status' => 'active',
        ]);
        $make('DISABLED', ['status' => 'disabled']);
        $make('PENDING', ['status' => 'pending']);
        $make('EXPIRED', ['expires_at' => now()->subDays(2)]);
        $make('EURO', ['currency_code' => 'EUR']);
        $make('GOOD', []);
        $make('OTHER', ['store_id' => 99]);

        foreach (['NOPE', 'DISABLED', 'PENDING', 'EXPIRED', 'EURO', 'OTHER'] as $code) {
            $this->calculateResponse([[$this->widgetId, 1]], ['giftCertificateCodes' => [$code]])
                ->assertStatus(422)->assertJsonPath('giftCertificateCode', $code);
        }
        $this->assertEquals(15, $this->calculate([[$this->widgetId, 1]], ['giftCertificateCodes' => ['GOOD']])['amount']);
    }

    public function test_settings_decide_what_can_be_bought(): void
    {
        $this->addToCart(50)->assertStatus(422);

        $this->enableCertificates();
        $this->addToCart(33)->assertStatus(422);
        $this->addToCart(50)->assertCreated();
        $this->getJson('/api/web/gift-certificates/settings', self::HEADERS)->assertOk()
            ->assertJsonPath('data.isEnabled', true)->assertJsonCount(6, 'data.templates');

        $this->enableCertificates(['valueMode' => 'range', 'minimumValue' => 10, 'maximumValue' => 40]);
        $this->addToCart(33)->assertCreated();
        $this->addToCart(41)->assertStatus(422);
        $preview = $this->postJson('/api/web/gift-certificates/preview', $this->certificate(20), self::HEADERS)->assertOk()->json('data.html');
        $this->assertStringContainsString('Grace', $preview);
        $this->assertSame(0, GiftCertificate::query()->count());
    }

    public function test_dashboard_templates_search_and_resend(): void
    {
        $settings = app(GiftCertificateSettingController::class);
        $list = $settings->templates()->getData(true)['data'];
        $this->assertCount(6, $list['templates'] ?? $list);

        $certificate = GiftCertificate::create([
            'store_id' => self::STORE_ID, 'code' => 'FIND-ME', 'amount' => 20, 'balance' => 20, 'currency_code' => 'USD', 'status' => 'active',
            'sender_name' => 'Ada', 'sender_email' => 'ada@example.test', 'recipient_name' => 'Grace', 'recipient_email' => 'grace@example.test',
        ]);
        $controller = app(GiftCertificateController::class);
        $found = $controller->index($this->request('GET', '/x', ['keyword' => 'FIND', 'amountFrom' => 10]));
        $this->assertStringContainsString('FIND-ME', $found->getContent());
        $this->assertStringNotContainsString('FIND-ME', $controller->index($this->request('GET', '/x', ['amountFrom' => 30]))->getContent());

        $this->assertSame(200, $controller->resend($certificate->id)->status());
        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('grace@example.test'));
    }

    // ------------------------------------------------------------ MKT-004 sender

    public function test_marketing_emails_come_from_the_store_profile_address(): void
    {
        $sender = app(StoreMailSender::class);
        $this->assertSame(
            ['from_email' => 'sales@alpha.example', 'from_name' => 'Alpha Store', 'reply_to' => 'sales@alpha.example'],
            $sender->headers(self::STORE_ID)
        );
        $sender->send(self::STORE_ID, 'x@example.test', ['subject' => 'S', 'html' => '<p>H</p>']);
        Mail::assertSent(TransactionalTemplatedMail::class, function ($mail) {
            $mail->build();

            return $mail->hasFrom('sales@alpha.example') && $mail->hasReplyTo('sales@alpha.example');
        });

        DB::connection('central')->table('stores')->update(['email' => null]);
        $this->assertSame([], $sender->headers(self::STORE_ID));
    }

    // ------------------------------------------------------------ helpers

    private function promotion(array $condition, array $reward, array $extra = [], string $frequency = 'once'): Promotion
    {
        return $this->savePromotion(['condition' => $condition, 'reward' => $reward, 'applyFrequency' => $frequency], $extra);
    }

    private function savePromotion(array $rules, array $extra = []): Promotion
    {
        return Promotion::create($extra + [
            'store_id' => self::STORE_ID, 'name' => 'Promotion ' . uniqid(), 'status' => Promotion::STATUS_ACTIVE,
            'currency' => 'USD', 'channel' => 'any', 'can_combine' => true, 'conditions' => $rules,
        ]);
    }

    private function enableCertificates(array $extra = []): void
    {
        $response = app(GiftCertificateSettingController::class)->update($this->request('PUT', '/x', $extra + [
            'currencyCode' => 'USD', 'isEnabled' => true, 'valueMode' => 'list', 'allowedValues' => [25, 50],
            'expires' => true, 'expiryNumber' => 1, 'expiryUnit' => 'years',
        ]));
        $this->assertSame(200, $response->status(), $response->getContent());
    }

    private function certificate(float $amount): array
    {
        return ['amount' => $amount, 'currencyCode' => 'USD', 'senderName' => 'Ada', 'senderEmail' => 'ada@example.test',
            'recipientName' => 'Grace', 'recipientEmail' => 'grace@example.test', 'message' => 'Enjoy', 'template' => 'birthday'];
    }

    private function addToCart(float $amount)
    {
        return $this->postJson('/api/web/gift-certificates/cart', $this->certificate($amount), self::HEADERS);
    }

    private function body(array $lines, array $extra, bool $shipping): array
    {
        return $extra + ($lines === [] ? [] : ['products' => array_map(fn ($line) => ['product_id' => $line[0], 'quantity' => $line[1]], $lines)]) + [
            'isMultiAddress' => false,
            'selectedCurrency' => ['id' => $this->currencyId, 'exchangeRate' => 1],
        ] + ($shipping ? ['method_id' => self::FLAT_ID, 'destination' => self::DEST] : []);
    }

    private function calculateResponse(array $lines, array $extra = [], bool $shipping = true)
    {
        return $this->postJson('/api/web/orders/order-calculate', $this->body($lines, $extra, $shipping), self::HEADERS);
    }

    private function calculate(array $lines, array $extra = [], bool $shipping = true): array
    {
        $response = $this->calculateResponse($lines, $extra, $shipping);
        $this->assertSame(200, $response->status(), $response->getContent());

        $data = $response->json('data');
        $data['amount'] /= 100; // cents, as the payment gateways take it

        return $data;
    }

    private function place(array $lines, int $cents, array $extra = [], bool $shipping = true)
    {
        return $this->postJson('/api/web/orders/place-order', $this->body($lines, $extra, $shipping) + [
            'paymentMethod' => 'Cash on delivery', 'paymentMethodCode' => 'cash_on_delivery',
            'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.test',
            'addressLine1' => '1 Main Street', 'city' => 'Bakersfield', 'state' => 'CA', 'zip' => '93313', 'country' => 'US',
            'amount' => $cents, 'shippingCost' => $shipping ? 10 : 0,
        ], self::HEADERS + ['Idempotency-Key' => uniqid('marketing-', true)]);
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
