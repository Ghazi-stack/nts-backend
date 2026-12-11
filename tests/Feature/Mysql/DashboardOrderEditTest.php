<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\OrderController;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Editing a placed (storefront) order from the dashboard:
 * PUT /api/dashboard/orders/update-order/{orderNumber}.
 *
 * Only the fields sent change; everything else keeps its value. The total
 * is recalculated only when an amount is edited, with the checkout formula
 * (items + shipping - coupon discount - manual discount). A placed order
 * holds its stock, so changed quantities move stock by the difference.
 *
 * @group mysql
 */
class DashboardOrderEditTest extends MysqlIntegrationTestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 4;
    private const ORDER_ID = 50;
    private const ORDER_NUMBER = '1001';

    private int $widgetId;
    private int $gadgetId;
    private int $customerId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false, 'mail.admin_notification_address' => null]);
        Mail::fake();

        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID,
            'name' => 'Store A', 'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        $this->widgetId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 30.00,
            'current_stock' => 8, 'track_inventory' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->gadgetId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Gadget', 'price' => 10.00,
            'current_stock' => 1, 'track_inventory' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs(User::findOrFail($adminId), 'sanctum');

        // A storefront order: 2 x Widget placed at 25.00 (the price then),
        // shipping 5, coupon 3, manual discount 2 -> total 50.
        $billingId = DB::table('billing_information')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'address_line_1' => '1 Test Street', 'city' => 'London',
            'payment_method' => 'card', 'shipping_method' => 'Ground', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'store_id' => self::STORE_ID, 'order_number' => self::ORDER_NUMBER, 'is_draft' => false,
            'status' => 'Awaiting Fulfillment', 'customer_id' => $this->customerId, 'billing_information_id' => $billingId,
            'total_amount' => 50, 'shipping_cost' => 5, 'discountAmount' => '3', 'manual_discount' => 2,
            'coupon_code' => 'SAVE3', 'comments' => 'Leave at door', 'staff_notes' => 'VIP',
            'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'store_id' => self::STORE_ID, 'order_id' => self::ORDER_ID, 'product_id' => $this->widgetId,
            'quantity' => 2, 'price' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_an_edit_without_amounts_changes_only_the_fields_sent(): void
    {
        $response = $this->update(['staffNotes' => 'Call before delivery']);

        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->where('id', self::ORDER_ID)->first();
        $this->assertSame('Call before delivery', $order->staff_notes);
        $this->assertSame('Leave at door', $order->comments);
        $this->assertSame('SAVE3', $order->coupon_code);
        $this->assertEquals(50, (float) $order->total_amount, 'The total is kept.');
        $this->assertEquals(5, (float) $order->shipping_cost);
        $this->assertSame(self::ORDER_NUMBER, $order->order_number);
        $this->assertSame(0, (int) $order->is_draft);
        $this->assertSame(1, DB::table('order_items')->where('order_id', self::ORDER_ID)->count());
        $this->assertSame(8, (int) DB::table('products')->where('id', $this->widgetId)->value('current_stock'));
    }

    public function test_shipping_address_edit_keeps_the_other_address_fields(): void
    {
        $response = $this->update(['billingInformation' => ['city' => 'Paris']]);

        $this->assertSame(200, $response->status(), $response->getContent());
        $billing = DB::table('billing_information')->first();
        $this->assertSame('Paris', $billing->city);
        $this->assertSame('1 Test Street', $billing->address_line_1);
        $this->assertSame('Ada', $billing->first_name);
        $this->assertEquals(50, (float) DB::table('orders')->where('id', self::ORDER_ID)->value('total_amount'));
    }

    public function test_item_edit_keeps_the_placed_price_moves_stock_and_recalculates_the_total(): void
    {
        // Widget 2 -> 3 (kept at its placed price 25, not the catalog 30); Gadget added.
        $response = $this->update(['products' => [
            ['productId' => $this->widgetId, 'quantity' => 3],
            ['productId' => $this->gadgetId, 'quantity' => 1],
        ]]);

        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertEquals(25, (float) DB::table('order_items')->where('product_id', $this->widgetId)->value('price'));
        $this->assertEquals(10, (float) DB::table('order_items')->where('product_id', $this->gadgetId)->value('price'));
        // 75 + 10 + shipping 5 - coupon 3 - manual 2.
        $this->assertEquals(85, (float) DB::table('orders')->where('id', self::ORDER_ID)->value('total_amount'));
        $this->assertSame(7, (int) DB::table('products')->where('id', $this->widgetId)->value('current_stock'));
        $this->assertSame(0, (int) DB::table('products')->where('id', $this->gadgetId)->value('current_stock'));

        // Removing a line returns its stock.
        $response = $this->update(['products' => [['productId' => $this->widgetId, 'quantity' => 1]]]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame(9, (int) DB::table('products')->where('id', $this->widgetId)->value('current_stock'));
        $this->assertSame(1, (int) DB::table('products')->where('id', $this->gadgetId)->value('current_stock'));
        $this->assertEquals(25, (float) DB::table('orders')->where('id', self::ORDER_ID)->value('total_amount'));
    }

    public function test_item_edit_without_stock_changes_nothing(): void
    {
        $response = $this->update(['products' => [
            ['productId' => $this->widgetId, 'quantity' => 2],
            ['productId' => $this->gadgetId, 'quantity' => 5],
        ]]);

        $this->assertSame(422, $response->status(), $response->getContent());
        $this->assertSame(1, DB::table('order_items')->where('order_id', self::ORDER_ID)->count());
        $this->assertSame(2, (int) DB::table('order_items')->where('order_id', self::ORDER_ID)->value('quantity'));
        $this->assertSame(1, (int) DB::table('products')->where('id', $this->gadgetId)->value('current_stock'));
        $this->assertEquals(50, (float) DB::table('orders')->where('id', self::ORDER_ID)->value('total_amount'));
    }

    public function test_the_response_returns_the_full_order(): void
    {
        $data = $this->update(['comments' => 'Ring the bell'])->getData(true)['data'];

        $this->assertSame(self::ORDER_NUMBER, $data['id']);
        $this->assertNotEmpty($data['products']);
    }

    public function test_a_coupon_is_validated_applied_and_recalculated_with_the_items(): void
    {
        // One use per customer: this order's own use must not block it.
        $couponId = DB::table('coupon_code')->insertGetId([
            'store_id' => self::STORE_ID, 'couponCode' => 'TENOFF', 'discountType' => 'percentage_discount',
            'discountAmount' => 10, 'enabled' => 1, 'limitUsesPerCustomer' => 1, 'maxUsesPerCustomer' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->update(['coupon' => ['id' => $couponId, 'couponCode' => 'TENOFF']]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->where('id', self::ORDER_ID)->first();
        $this->assertSame('TENOFF', $order->coupon_code);
        $this->assertEquals(5, (float) $order->discountAmount);      // 10% of 50
        $this->assertEquals(48, (float) $order->total_amount);       // 50 + 5 - 5 - 2

        // Items change: the order's coupon is recalculated (10% of 100).
        $response = $this->update(['products' => [['productId' => $this->widgetId, 'quantity' => 4]]]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->where('id', self::ORDER_ID)->first();
        $this->assertSame('TENOFF', $order->coupon_code);
        $this->assertEquals(10, (float) $order->discountAmount);
        $this->assertEquals(93, (float) $order->total_amount);       // 100 + 5 - 10 - 2

        // coupon: null removes it.
        $response = $this->update(['coupon' => null]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->where('id', self::ORDER_ID)->first();
        $this->assertNull($order->coupon_code);
        $this->assertEquals(0, (float) $order->discountAmount);
        $this->assertEquals(103, (float) $order->total_amount);
    }

    public function test_an_unknown_coupon_changes_nothing(): void
    {
        $response = $this->update(['coupon' => ['id' => 999, 'couponCode' => 'NOPE']]);

        $this->assertSame(404, $response->status(), $response->getContent());
        $this->assertSame('SAVE3', DB::table('orders')->where('id', self::ORDER_ID)->value('coupon_code'));
    }

    public function test_custom_shipping_and_manual_discount_recalculate_the_total(): void
    {
        $response = $this->update([
            'shippingMethod' => ['method' => 'custom', 'cost' => 12, 'name' => 'Courier'],
            'manualDiscount' => 10,
        ]);

        $this->assertSame(200, $response->status(), $response->getContent());
        $order = DB::table('orders')->where('id', self::ORDER_ID)->first();
        $this->assertEquals(12, (float) $order->shipping_cost);
        $this->assertEquals(10, (float) $order->manual_discount);
        $this->assertEquals(49, (float) $order->total_amount);       // 50 + 12 - 3 - 10
        $this->assertSame('Courier', json_decode(DB::table('billing_information')->value('shipping_data'), true)['display_name']);
    }

    public function test_preview_returns_the_new_total_and_saves_nothing(): void
    {
        $response = $this->update([
            'products' => [['productId' => $this->widgetId, 'quantity' => 3]],
            'preview'  => true,
        ]);

        $this->assertSame(200, $response->status(), $response->getContent());
        $data = $response->getData(true)['data'];
        $this->assertEquals(75, $data['subtotal']);
        $this->assertEquals(75, $data['totalAmount']);               // 75 + 5 - 3 - 2
        $this->assertEquals(50, $data['previousTotal']);
        $this->assertSame(2, (int) DB::table('order_items')->where('order_id', self::ORDER_ID)->value('quantity'));
        $this->assertEquals(50, (float) DB::table('orders')->where('id', self::ORDER_ID)->value('total_amount'));
        $this->assertSame(8, (int) DB::table('products')->where('id', $this->widgetId)->value('current_stock'));
    }

    private function update(array $payload)
    {
        $request = Request::create('/api/dashboard/orders/update-order/' . self::ORDER_NUMBER, 'PUT', $payload);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        if ($user = auth('sanctum')->user()) {
            $request->setUserResolver(fn () => $user);
        }
        $this->app->instance('request', $request);

        return app(OrderController::class)->updateFromDashboard($request, self::ORDER_NUMBER);
    }
}
