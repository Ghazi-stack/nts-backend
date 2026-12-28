<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\CouponCodeController;
use App\Http\Controllers\api\FedEx\CheckoutShippingController;
use App\Http\Controllers\api\Web\CartController;
use App\Http\Controllers\Api\Web\CheckoutFormDataController;
use App\Models\User;
use App\Services\CartContextService;
use App\Services\TenantCredentialResolver;
use App\Support\GuestSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Regression tests for the cart / checkout-form / shipping-rates / coupon
 * findings of docs/FRONTEND-ORDER-PAYMENT-INTEGRATION.md §9
 * (11, 27, 28, 29, 30, 32, 35).
 *
 * @group mysql
 */
class CartCheckoutAuditFixesTest extends MysqlIntegrationTestCase
{
    private const STORE_ID = 4;
    private const OTHER_STORE_ID = 5;
    private const METHOD_ID = 41;

    private int $productId;
    private User $shopper;

    protected function setUp(): void
    {
        parent::setUp();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => 'store-abcdefghijkl', 'legacy_store_id' => self::STORE_ID, 'name' => 'Alpha Store',
            'base_url' => 'https://alpha.example', 'tenant_database' => self::TENANT_DB,
            'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->productId = $this->product(['name' => 'Widget', 'sku' => 'W-1', 'track_inventory' => 1]);

        $zoneId = DB::table('shipping_zones')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'United States', 'zone_type' => 'country',
            'countries' => json_encode(['US']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipping_methods')->insert([
            'id' => self::METHOD_ID, 'shipping_zone_id' => $zoneId, 'store_id' => self::STORE_ID, 'method_type' => 'flat_rate',
            'display_name' => 'Standard', 'is_active' => true, 'flat_rate_amount' => 12.50, 'flat_rate_type' => 'per_order',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $shopperId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->shopper = User::on('tenant')->findOrFail($shopperId);
    }

    // ------------------------------------------------------------ #11 / #29

    public function test_cart_update_validation_error_is_422_and_quantity_is_checked_against_stock(): void
    {
        $cartId = $this->guestCartRow('guest-a', 1);

        foreach ([['quantity' => 0], []] as $body) {
            $response = app(CartController::class)->updateCart($this->request('PUT', '/x', $body, ['X-Session-ID' => 'guest-a']), $cartId);
            $this->assertSame(422, $response->status(), $response->getContent());
            $json = $response->getData(true);
            $this->assertFalse($json['status']);
            $this->assertSame('Validation failed.', $json['message']);
            $this->assertArrayHasKey('quantity', $json['errors']);
        }

        // Same stock rule as add-cart: stock is 10.
        $tooMany = app(CartController::class)->updateCart($this->request('PUT', '/x', ['quantity' => 11], ['X-Session-ID' => 'guest-a']), $cartId);
        $this->assertSame(422, $tooMany->status(), $tooMany->getContent());
        $this->assertSame('Only 10 item(s) available in stock.', $tooMany->getData(true)['message']);
        $this->assertSame(1, (int) DB::table('carts')->where('id', $cartId)->value('quantity'));

        $ok = app(CartController::class)->updateCart($this->request('PUT', '/x', ['quantity' => 10], ['X-Session-ID' => 'guest-a']), $cartId);
        $this->assertSame(200, $ok->status(), $ok->getContent());
        $this->assertSame(10, (int) DB::table('carts')->where('id', $cartId)->value('quantity'));
    }

    public function test_add_cart_applies_the_same_product_checks_as_add_by_sku(): void
    {
        $cases = [
            'another store\'s product' => [$this->product(['store_id' => self::OTHER_STORE_ID]), 404, 'Product not found.'],
            'hidden from storefront' => [$this->product(['visible_on_storefront' => 0]), 404, 'Product not found.'],
            'call for price (status)' => [$this->product(['purchasability_status' => 'callForPrice']), 422, 'This product is call for price.'],
            'call for price (no price)' => [$this->product(['price' => 0]), 422, 'This product is call for price.'],
            'not purchasable' => [$this->product(['allow_purchase' => 0]), 422, 'This product is not available for purchase.'],
        ];

        foreach ($cases as $label => [$productId, $status, $message]) {
            $response = app(CartController::class)->storeCart($this->request('POST', '/x', ['productId' => $productId, 'quantity' => 1], ['X-Session-ID' => 'guest-b']));
            $this->assertSame($status, $response->status(), "{$label}: " . $response->getContent());
            $this->assertSame($message, $response->getData(true)['message'], $label);

            // add-by-sku answers the same for the same product.
            $sku = DB::table('products')->where('id', $productId)->value('sku');
            $bySku = app(CartController::class)->storeCartBySku($this->request('POST', '/x', ['sku' => $sku, 'quantity' => 1], ['X-Session-ID' => 'guest-b']));
            $this->assertSame($status, $bySku->status(), "{$label} (by SKU)");
        }
        $this->assertSame(0, DB::table('carts')->count(), 'Nothing was added.');

        $added = app(CartController::class)->storeCart($this->request('POST', '/x', ['productId' => $this->productId, 'quantity' => 2], ['X-Session-ID' => 'guest-b']));
        $this->assertSame(201, $added->status(), $added->getContent());
        $this->assertSame($this->productId, $added->getData(true)['data']['productId']);
    }

    // ------------------------------------------------------------------ #35

    public function test_guest_session_is_normalized_and_rows_saved_with_quotes_are_still_found(): void
    {
        $this->assertSame('guest-c', GuestSession::normalize('  "guest-c" '));
        $this->assertNull(GuestSession::normalize(' "" '));

        // A cart row saved before normalization, with the quoted header.
        $legacyCartId = $this->guestCartRow('"guest-c"', 1);

        // Unquoted header: the quoted row is listed and incremented, not duplicated.
        $list = app(CartController::class)->index($this->request('GET', '/x', [], ['X-Session-ID' => 'guest-c']));
        $this->assertSame([$legacyCartId], array_column($list->getData(true)['data'], 'id'));

        $added = app(CartController::class)->storeCart($this->request('POST', '/x', ['productId' => $this->productId, 'quantity' => 1], ['X-Session-ID' => 'guest-c']));
        $this->assertSame(201, $added->status(), $added->getContent());
        $this->assertSame(1, DB::table('carts')->whereNull('deleted_at')->count());
        $this->assertSame(2, (int) DB::table('carts')->where('id', $legacyCartId)->value('quantity'));

        // New rows are stored normalized whatever spelling is sent.
        $other = $this->product(['sku' => 'W-2']);
        app(CartController::class)->storeCart($this->request('POST', '/x', ['productId' => $other, 'quantity' => 1], ['X-Session-ID' => '  "guest-c"  ']));
        $this->assertSame('guest-c', DB::table('carts')->where('product_id', $other)->value('session_id'));

        // Shipping rates and the saved rate see the whole cart for any spelling.
        $rates = app(CheckoutShippingController::class)->getRates($this->request('POST', '/x', [
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'], 'currency' => 'USD',
        ], ['X-Session-ID' => "'guest-c'"]));
        $this->assertSame(200, $rates->status(), $rates->getContent());
        $saved = app(CartController::class)->saveShippingRate($this->request('POST', '/x', [
            'countryCode' => 'US', 'state' => 'CA', 'zip' => '93313', 'currency' => 'USD', 'rate' => ['method_id' => self::METHOD_ID],
        ], ['X-Session-ID' => '"guest-c"']));
        $this->assertSame(201, $saved->status(), $saved->getContent());
        $this->assertSame('guest-c', DB::table('cart_shipping_rates')->value('session_id'));
        $this->assertCount(2, $saved->getData(true)['data']['cartIds']);

        // Checkout form: a quoted legacy row is found and updated in place.
        $formId = DB::table('checkout_form_data')->insertGetId([
            'store_id' => self::STORE_ID, 'session_id' => '"guest-c"', 'billing_form_data' => json_encode(['firstName' => 'Old']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $form = app(CheckoutFormDataController::class)->store($this->request('POST', '/x', [
            'billingFormData' => ['firstName' => 'New'], 'shippingFormData' => ['city' => 'LA'],
        ], ['X-Session-ID' => 'guest-c']));
        $this->assertSame(200, $form->status(), $form->getContent());
        $this->assertSame(1, DB::table('checkout_form_data')->count());
        $this->assertSame('guest-c', DB::table('checkout_form_data')->where('id', $formId)->value('session_id'));
        $read = app(CheckoutFormDataController::class)->index($this->request('GET', '/x', [], ['X-Session-ID' => '"guest-c"']));
        $this->assertSame(['firstName' => 'New'], $read->getData(true)['data']['billingFormData']);

        // Another guest never sees these rows.
        $stranger = app(CartController::class)->index($this->request('GET', '/x', [], ['X-Session-ID' => 'guest-z']));
        $this->assertSame([], $stranger->getData(true)['data']);

        // Transfer after login moves every spelling of the guest cart.
        Sanctum::actingAs($this->shopper);
        $transfer = app(CartController::class)->transferGuestCartToUser($this->request('POST', '/x', [], ['X-Session-ID' => '"guest-c"']));
        $this->assertSame(200, $transfer->status(), $transfer->getContent());
        $this->assertSame(2, DB::table('carts')->whereNull('deleted_at')->where('user_id', $this->shopper->id)->count());
    }

    // ------------------------------------------------------------------ #30

    public function test_responses_carry_camel_case_aliases_next_to_the_existing_keys(): void
    {
        $this->guestCartRow('guest-d', 2);

        $rates = app(CheckoutShippingController::class)->getRates($this->request('POST', '/x', [
            'destination' => ['countryCode' => 'US', 'state' => 'CA', 'postalCode' => '93313'], 'currency' => 'USD',
        ], ['X-Session-ID' => 'guest-d']));
        $this->assertSame(200, $rates->status(), $rates->getContent());
        $data = $rates->getData(true)['data'];
        $rate = $data['rates']['rates'][0];
        $this->assertEquals(12.5, $rate['total_charge']);
        $this->assertSame($rate['total_charge'], $rate['totalCharge']);
        $this->assertSame(self::METHOD_ID, $rate['method_id']);
        $this->assertSame(self::METHOD_ID, $rate['methodId']);
        $this->assertSame('flat_rate', $rate['serviceType']);
        $this->assertSame('country', $data['rates']['zone']['type']);
        $this->assertSame($data['package']['total_weight'], $data['package']['totalWeight']);

        $form = app(CheckoutFormDataController::class)->store($this->request('POST', '/x', [
            'billingFormData' => ['first_name' => 'Ada'], 'shippingFormData' => null,
        ], ['X-Session-ID' => 'guest-d']))->getData(true)['data'];
        foreach (['store_id' => 'storeId', 'session_id' => 'sessionId', 'billing_form_data' => 'billingFormData', 'shipping_form_data' => 'shippingFormData', 'created_at' => 'createdAt'] as $snake => $camel) {
            $this->assertArrayHasKey($snake, $form);
            $this->assertSame($form[$snake], $form[$camel], $camel);
        }
        // The saved form JSON is returned exactly as it was sent.
        $this->assertSame(['first_name' => 'Ada'], $form['billingFormData']);

        $invalid = app(CheckoutFormDataController::class)->store($this->request('POST', '/x', ['billingFormData' => 'text'], ['X-Session-ID' => 'guest-d']));
        $this->assertSame(422, $invalid->status());
        $this->assertSame(false, $invalid->getData(true)['status']);
        $this->assertArrayHasKey('billingFormData', $invalid->getData(true)['errors']);

        $cleared = app(CartController::class)->clearCart($this->request('DELETE', '/x', [], ['X-Session-ID' => 'guest-d']))->getData(true);
        $this->assertSame(['deletedItems' => 1], $cleared['data']);
    }

    public function test_checkout_form_is_emptied_once_the_cart_is_empty(): void
    {
        $form = fn (string $session) => app(CheckoutFormDataController::class)
            ->index($this->request('GET', '/x', [], ['X-Session-ID' => $session]))->getData(true);

        // Guest with items: the saved form is returned.
        $cartId = $this->guestCartRow('guest-e', 1);
        app(CheckoutFormDataController::class)->store($this->request('POST', '/x', [
            'billingFormData' => ['firstName' => 'Ada'],
        ], ['X-Session-ID' => 'guest-e']));
        $this->assertSame(['firstName' => 'Ada'], $form('guest-e')['data']['billingFormData']);

        // Last item removed: the form is empty and deleted.
        app(CartController::class)->clearCart($this->request('DELETE', '/x', [], ['X-Session-ID' => 'guest-e']));
        $this->assertSoftDeleted('carts', ['id' => $cartId], 'tenant');
        $read = $form('guest-e');
        $this->assertTrue($read['status']);
        $this->assertNull($read['data']);
        $this->assertSame(0, DB::table('checkout_form_data')->where('session_id', 'guest-e')->count());

        // Another guest's form, with that guest's cart still full, is kept.
        $this->guestCartRow('guest-f', 1);
        app(CheckoutFormDataController::class)->store($this->request('POST', '/x', [
            'billingFormData' => ['firstName' => 'Bob'],
        ], ['X-Session-ID' => 'guest-f']));
        $this->assertSame(['firstName' => 'Bob'], $form('guest-f')['data']['billingFormData']);

        // Signed-in shopper: removing the last product deletes the saved form
        // right away (before any GET).
        Sanctum::actingAs($this->shopper);
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(CheckoutFormDataController::class)->store($this->request('POST', '/x', [
            'billingFormData' => ['billingFirstName' => 'Aroz'], 'shippingFormData' => ['country' => 'DE'],
        ]));
        $this->assertSame(1, DB::table('checkout_form_data')->where('user_id', $this->shopper->id)->count());
        $removed = app(CartController::class)->removeProduct($this->request('POST', '/x', ['product_id' => $this->productId]));
        $this->assertSame(200, $removed->status(), $removed->getContent());
        $this->assertSame(0, DB::table('checkout_form_data')->where('user_id', $this->shopper->id)->count());
        $this->assertSame(1, DB::table('checkout_form_data')->where('session_id', 'guest-f')->count(), 'Other shoppers keep theirs.');
        $this->assertNull(app(CheckoutFormDataController::class)->index($this->request('GET', '/x'))->getData(true)['data']);

        // Signed-in shopper with an open draft: the draft's items count, not the
        // (empty) normal cart.
        app(CartContextService::class)->setCurrentDraft(self::STORE_ID, $this->shopper, null, 'quote-e');
        DB::table('carts')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'product_id' => $this->productId,
            'quantity' => 1, 'isdraftcart' => 1, 'quote_token' => 'quote-e', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('checkout_form_data')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->shopper->id, 'quote_token' => 'quote-e',
            'billing_form_data' => json_encode(['firstName' => 'Draft']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $draft = app(CheckoutFormDataController::class)->index($this->request('GET', '/x'))->getData(true);
        $this->assertSame(['firstName' => 'Draft'], $draft['data']['billingFormData']);
    }

    // ------------------------------------------------------------------ #32

    public function test_shipping_rates_without_currency_use_the_store_default_currency(): void
    {
        DB::table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'GBP', 'name' => 'GBP', 'symbol' => '£', 'exchange_rate' => 1,
            'decimal_places' => 2, 'enabled' => true, 'is_default' => true, 'is_transactional' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->guestCartRow('guest-e', 1);

        $response = app(CheckoutShippingController::class)->getRates($this->request('POST', '/x', [
            'destination' => ['country_code' => 'US', 'state' => 'CA', 'postal_code' => '93313'],
        ], ['X-Session-ID' => 'guest-e']));

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame('GBP', $response->getData(true)['data']['rates']['rates'][0]['currency']);
    }

    // ------------------------------------------------------------------ #28

    public function test_coupon_check_is_read_only_and_apply_records_the_pending_coupon(): void
    {
        DB::table('coupon_code')->insert([
            'store_id' => self::STORE_ID, 'couponCode' => 'SAVE10', 'couponName' => '10% off', 'discountType' => 'percentage_discount',
            'discountAmount' => '10', 'enabled' => 1, 'appliesToProducts' => 0, 'appliesToCategories' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $headers = ['X-Session-ID' => '"guest-f"'];

        $check = app(CouponCodeController::class)->showWebCouponCode($this->request('GET', '/x', ['couponCode' => 'SAVE10'], $headers));
        $this->assertSame(200, $check->status(), $check->getContent());
        $this->assertSame('Coupon is valid.', $check->getData(true)['message']);
        $this->assertSame(0, DB::table('coupon_usages')->count(), 'The GET check writes nothing.');

        // Without an identity the check still answers 400 as before.
        $anonymous = app(CouponCodeController::class)->showWebCouponCode($this->request('GET', '/x', ['couponCode' => 'SAVE10']));
        $this->assertSame(400, $anonymous->status());

        // Applying records one pending usage (normalized session), reused on repeat.
        foreach ([1, 2] as $attempt) {
            $apply = app(CouponCodeController::class)->applyWebCouponCode($this->request('POST', '/x', ['couponCode' => 'SAVE10'], $headers));
            $this->assertSame(200, $apply->status(), $apply->getContent());
        }
        $this->assertSame(1, DB::table('coupon_usages')->count());
        $usage = DB::table('coupon_usages')->first();
        $this->assertSame('guest-f', $usage->session_id);
        $this->assertSame(0, (int) $usage->user_used);

        // The storefront restores the applied coupon with any spelling of the session.
        $mine = app(CouponCodeController::class)->getMyCouponUsage($this->request('GET', '/x', [], ['X-Session-ID' => 'guest-f']));
        $this->assertSame('SAVE10', $mine->getData(true)['data']['coupon_code']);

        // A later GET check still writes nothing.
        app(CouponCodeController::class)->showWebCouponCode($this->request('GET', '/x', ['couponCode' => 'SAVE10'], $headers));
        $this->assertSame(1, DB::table('coupon_usages')->count());
    }

    // ------------------------------------------------------------------ #27

    public function test_signed_in_saved_shipping_rate_is_cleared_for_the_checked_out_context_only(): void
    {
        $otherUserId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Bob', 'email' => 'bob@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $rate = fn (array $attrs) => DB::table('cart_shipping_rates')->insertGetId($attrs + [
            'store_id' => self::STORE_ID, 'cart_ids' => json_encode([1]), 'country' => 'US', 'state' => 'CA', 'zip' => '93313', 'service_type' => 'flat_rate',
            'method_type' => 'flat_rate', 'total_charge' => 12.5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $normal = $rate(['user_id' => $this->shopper->id]);
        $draft = $rate(['user_id' => $this->shopper->id, 'quote_token' => 'draft-token-1']);
        $otherUser = $rate(['user_id' => $otherUserId]);
        $otherStore = $rate(['user_id' => $this->shopper->id, 'store_id' => self::OTHER_STORE_ID]);

        $context = app(CartContextService::class);

        // Normal cart checkout: only this shopper's normal-cart rate in this store.
        $this->assertSame(1, $context->clearSavedShippingRate(self::STORE_ID, $this->shopper, null));
        $this->assertSame([$draft, $otherUser, $otherStore], DB::table('cart_shipping_rates')->orderBy('id')->pluck('id')->all());
        $this->assertNotContains($normal, DB::table('cart_shipping_rates')->pluck('id')->all());

        // Draft checkout: only that draft's rate.
        $this->assertSame(1, $context->clearSavedShippingRate(self::STORE_ID, $this->shopper, 'draft-token-1'));
        $this->assertSame([$otherUser, $otherStore], DB::table('cart_shipping_rates')->orderBy('id')->pluck('id')->all());

        // No user: nothing.
        $this->assertSame(0, $context->clearSavedShippingRate(self::STORE_ID, null, null));
    }

    // -------------------------------------------------------------- helpers

    private function product(array $attrs = []): int
    {
        static $sequence = 0;
        $sequence++;

        return DB::table('products')->insertGetId($attrs + [
            'store_id' => self::STORE_ID, 'name' => 'Product ' . $sequence, 'sku' => 'SKU-' . $sequence . '-' . uniqid(),
            'price' => 25, 'current_stock' => 10, 'weight' => 1, 'visible_on_storefront' => 1, 'allow_purchase' => 1,
            'purchasability_status' => 'available', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function guestCartRow(string $sessionId, int $quantity): int
    {
        return DB::table('carts')->insertGetId([
            'store_id' => self::STORE_ID, 'session_id' => $sessionId, 'product_id' => $this->productId,
            'quantity' => $quantity, 'isdraftcart' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function request(string $method, string $uri, array $parameters = [], array $headers = []): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create($uri, $method, $parameters, [], [], $server);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        $this->app->instance('request', $request);

        return $request;
    }
}
