<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\ReturnRequest;
use App\Services\OrderStatusNotificationService;
use App\Services\Refunds\OrderRefundService;
use App\Services\Refunds\OrderReturnService;
use App\Services\Refunds\RefundDeclinedException;
use App\Services\Refunds\StripeRefundGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * BigCommerce-style refunds and item-level returns, against an in-memory
 * tenant schema with a fake Stripe gateway.
 */
class OrderRefundAndReturnTest extends TestCase
{
    private const STORE = 4;

    private FakeStripeRefundGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tenant');
        $this->createSchema();

        $this->gateway = new FakeStripeRefundGateway();
        $this->app->instance(StripeRefundGateway::class, $this->gateway);
        $this->app->instance(OrderStatusNotificationService::class, \Mockery::mock(OrderStatusNotificationService::class)->shouldIgnoreMissing());
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        parent::tearDown();
    }

    /** The scenario run on BigCommerce order 209: partial, then all remaining. */
    public function test_partial_item_shipping_handling_refund_then_all_remaining(): void
    {
        $order = $this->order();
        $service = app(OrderRefundService::class);

        $refundable = $service->refundable($order);
        $this->assertTrue($refundable['isRefundable']);
        $this->assertSame(310.02, $refundable['summary']['availableFunds']);
        $this->assertSame(100.0, $refundable['shipping']['refundable']);
        $this->assertSame(10.0, $refundable['handling']['refundable']);
        $this->assertSame('Refund entire order', $refundable['refundModes'][1]['label']);

        $items = [
            ['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 1],
            ['itemType' => 'SHIPPING', 'amount' => 10],
            ['itemType' => 'HANDLING', 'amount' => 5],
        ];
        $quote = $service->quote($order, ['items' => $items]);
        $this->assertSame(115.01, $quote['totalRefundAmount']);
        $this->assertSame(0.0, $quote['adjustment']);
        $methods = collect($quote['refundMethods'])->keyBy('providerId');
        $this->assertTrue($methods['stripe']['isAvailable']);
        $this->assertFalse($methods['storecredit']['isAvailable'], 'guest order: no store credit');
        $this->assertTrue($methods['custom']['isAvailable']);

        $service->create($order, [
            'items'    => $items,
            'reason'   => 'QA partial refund',
            'payments' => [['providerId' => 'stripe', 'amount' => 115.01, 'offline' => false]],
        ], 7);

        $this->assertSame([[11501, 'pi_test']], $this->gateway->refunds);
        $this->assertSame('Partially Refunded', $order->fresh()->status);
        $this->assertSame('partially_refunded', DB::connection('tenant')->table('payments')->value('payment_status'));

        $state = $service->refundable($order->fresh());
        $this->assertSame(195.01, $state['summary']['availableFunds']);
        $this->assertSame(1, $state['items'][0]['quantityRefundable']);
        $this->assertSame(90.0, $state['shipping']['refundable']);
        $this->assertSame(5.0, $state['handling']['refundable']);
        $this->assertSame('Refund all remaining items', $state['refundModes'][1]['label']);

        // Remaining, paid back outside the platform (BigCommerce "third party provider").
        $service->create($order->fresh(), [
            'allRemaining' => true,
            'payments'     => [['providerId' => 'custom', 'amount' => 195.01]],
        ]);

        $this->assertSame('Refunded', $order->fresh()->status);
        $this->assertCount(1, $this->gateway->refunds, 'custom method never calls Stripe');
        $history = $service->history($order->fresh());
        $this->assertSame(310.02, $history['refundedAmount']);
        $this->assertSame(0.0, $history['availableFunds']);
        $this->assertCount(2, $history['refunds']);
        $this->assertFalse($service->refundable($order->fresh())['isRefundable']);
        $this->assertTrue(DB::connection('tenant')->table('order_timelines')->where('event_type', 'order_refunded')->exists());
    }

    public function test_validation_rules(): void
    {
        $order = $this->order();
        $service = app(OrderRefundService::class);

        $this->assertValidationFails(fn () => $service->quote($order, ['items' => [['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 3]]]), 'items.0.quantity');
        $this->assertValidationFails(fn () => $service->quote($order, ['items' => [['itemType' => 'PRODUCT', 'itemId' => 99, 'quantity' => 1]]]), 'items.0.itemId');
        $this->assertValidationFails(fn () => $service->quote($order, ['items' => [['itemType' => 'SHIPPING', 'amount' => 100.5]]]), 'items.0.amount');
        $this->assertValidationFails(fn () => $service->quote($order, ['items' => [['itemType' => 'ORDER', 'amount' => 400]]]), 'items.0.amount');
        $this->assertValidationFails(fn () => $service->quote($order, [
            'items' => [['itemType' => 'ORDER', 'amount' => 10]],
            'merchantCalculatedOverride' => ['totalAmount' => 500],
        ]), 'merchantCalculatedOverride.totalAmount');
        $this->assertValidationFails(fn () => $service->create($order, [
            'items'    => [['itemType' => 'ORDER', 'amount' => 10]],
            'payments' => [['providerId' => 'stripe', 'amount' => 9]],
        ]), 'payments');
        $this->assertValidationFails(fn () => $service->create($order, [
            'items'    => [['itemType' => 'ORDER', 'amount' => 10]],
            'payments' => [['providerId' => 'storecredit', 'amount' => 10]],
        ]), 'payments.0.providerId');

        $this->assertSame(0, OrderRefund::count());
    }

    public function test_override_store_credit_and_restock(): void
    {
        $order = $this->order(customerId: 5);
        $service = app(OrderRefundService::class);

        $quote = $service->quote($order, [
            'items' => [['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 2]],
            'merchantCalculatedOverride' => ['totalAmount' => 150],
        ]);
        $this->assertSame(150.0, $quote['totalRefundAmount']);
        $this->assertTrue($quote['usesMerchantOverride']);

        $refund = $service->create($order, [
            'items'         => [['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 2]],
            'merchantCalculatedOverride' => ['totalAmount' => 150],
            'returnToStock' => true,
            'payments'      => [
                ['providerId' => 'storecredit', 'amount' => 100],
                ['providerId' => 'stripe', 'amount' => 50, 'offline' => true],
            ],
        ]);

        $this->assertTrue($refund->returned_to_stock);
        $this->assertSame(7, (int) DB::connection('tenant')->table('products')->value('current_stock'));
        $this->assertSame('100.00', number_format((float) DB::connection('tenant')->table('customers')->value('store_credit'), 2));
        $this->assertSame([], $this->gateway->refunds, 'processed externally: Stripe not called');
        $this->assertSame('Partially Refunded', $order->fresh()->status);
    }

    public function test_discounted_order_is_capped_with_an_adjustment(): void
    {
        $order = $this->order(total: 200.02); // 2 x 100.01 + 110 shipping, minus a 110 discount
        $quote = app(OrderRefundService::class)->quote($order, ['allRemaining' => true]);

        $this->assertSame(310.02, $quote['subtotal']);
        $this->assertSame(-110.0, $quote['adjustment']);
        $this->assertSame(200.02, $quote['totalRefundAmount']);
    }

    public function test_uncaptured_payment_can_only_be_voided_in_full(): void
    {
        $order = $this->order(paymentStatus: 'authorized');
        $service = app(OrderRefundService::class);

        $partial = collect($service->quote($order, ['items' => [['itemType' => 'ORDER', 'amount' => 10]]])['refundMethods'])->keyBy('providerId');
        $this->assertFalse($partial['stripe']['isAvailable']);
        $this->assertSame('void', $partial['stripe']['action']);
        $this->assertFalse($partial['custom']['isAvailable']);

        $service->create($order, ['allRemaining' => true, 'payments' => [['providerId' => 'stripe', 'amount' => 310.02]]]);

        $this->assertSame(['pi_test'], $this->gateway->voids);
        $this->assertSame('cancelled', DB::connection('tenant')->table('payments')->value('payment_status'));
        $this->assertSame('Refunded', $order->fresh()->status);
    }

    public function test_declined_gateway_refund_records_nothing(): void
    {
        $order = $this->order(customerId: 5);
        $this->gateway->decline = true;

        try {
            app(OrderRefundService::class)->create($order, [
                'items'         => [['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 1]],
                'returnToStock' => true,
                'payments'      => [
                    ['providerId' => 'storecredit', 'amount' => 50],
                    ['providerId' => 'stripe', 'amount' => 50.01],
                ],
            ]);
            $this->fail('Expected the refund to be declined.');
        } catch (RefundDeclinedException $e) {
            $this->assertStringContainsString('card_declined', $e->getMessage());
        }

        $this->assertSame(0, OrderRefund::count());
        $this->assertSame(0.0, (float) DB::connection('tenant')->table('customers')->value('store_credit'));
        $this->assertSame(5, (int) DB::connection('tenant')->table('products')->value('current_stock'));
        $this->assertSame('Shipped', $order->fresh()->status);
    }

    /** Bank deposit order: the original offline method is offered, always offline. */
    public function test_offline_payment_method_is_offered(): void
    {
        $order = $this->order();
        DB::connection('tenant')->table('payments')->delete();
        DB::connection('tenant')->table('billing_information')->update(['payment_method' => 'Bank deposit']);
        $order = $order->fresh();
        $service = app(OrderRefundService::class);

        $methods = collect($service->quote($order, ['orderLevelAmount' => 5, 'items' => [['itemType' => 'ORDER', 'amount' => 5]]])['refundMethods'])->keyBy('providerId');
        $this->assertArrayNotHasKey('stripe', $methods->all());
        $this->assertSame('Bank deposit', $methods['offline']['providerDescription']);
        $this->assertTrue($methods['offline']['offline']);

        $refund = $service->create($order, [
            'items'    => [['itemType' => 'ORDER', 'amount' => 5]],
            'payments' => [['providerId' => 'offline', 'amount' => 5, 'offline' => false]],
        ]);
        $this->assertTrue($refund->payments->first()->offline);
        $this->assertSame([], $this->gateway->refunds);
        $this->assertSame('Partially Refunded', $order->fresh()->status);
        $timeline = json_decode((string) DB::connection('tenant')->table('order_timelines')->where('event_type', 'order_partially_refunded')->value('details'), true);
        $this->assertSame('This was an order level refund', $timeline['refund_type'] ?? null);
    }

    /** billing_information holds the shipping address; the refund page must show the billing one. */
    public function test_refund_page_shows_billing_address_and_order_source(): void
    {
        $order = $this->order();
        $db = DB::connection('tenant');
        $db->table('billing_information')->update(['address_line_1' => '200 N Spring St', 'city' => 'Los Angeles']);
        $db->table('orders')->update(['billing_address' => json_encode([
            'first_name' => 'Billing', 'last_name' => 'Person', 'address_line_1' => '1 Market St', 'city' => 'San Francisco',
        ])]);

        $page = app(OrderRefundService::class)->refundable($order->fresh());
        $this->assertSame('Billing Person', $page['customer']['name']);
        $this->assertSame('1 Market St', $page['customer']['billingAddress']['addressLine1']);
        $this->assertSame('San Francisco', $page['customer']['billingAddress']['city']);
        $this->assertNull($page['summary']['channel']);
        $this->assertSame('Storefront', $page['summary']['orderSource']);

        // No separate billing address saved: billing is the same as shipping.
        $db->table('orders')->update(['billing_address' => null, 'channel' => 'admin-panel']);
        $page = app(OrderRefundService::class)->refundable($order->fresh());
        $this->assertSame('200 N Spring St', $page['customer']['billingAddress']['addressLine1']);
        $this->assertSame('Manual', $page['summary']['orderSource']);
    }

    public function test_legacy_full_refund_leaves_nothing_to_refund(): void
    {
        $order = $this->order(status: 'Refunded');
        $this->assertFalse(app(OrderRefundService::class)->refundable($order)['isRefundable']);
    }

    public function test_order_list_refund_summary_matches_history(): void
    {
        $service = app(OrderRefundService::class);
        $summary = function (Order $order) use ($service) {
            $order = $order->fresh()->load(['refunds.items.orderItem.product', 'refunds.payments']);

            return $service->summaryFromLoaded($order, 2);
        };
        $expected = fn (array $history) => [
            'refundedAmount' => $history['refundedAmount'],
            'availableFunds' => $history['availableFunds'],
            'refunds'        => $history['refunds'],
        ];

        $order = $this->order();
        $this->assertSame(['refundedAmount' => 0.0, 'availableFunds' => 310.02, 'refunds' => []], $summary($order));

        $service->create($order, [
            'items'    => [['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 1]],
            'payments' => [['providerId' => 'custom', 'amount' => 100.01]],
        ], 7);
        $service->create($order->fresh(), [
            'items'    => [['itemType' => 'SHIPPING', 'amount' => 10]],
            'payments' => [['providerId' => 'custom', 'amount' => 10]],
        ], 7);

        $this->assertSame($expected($service->history($order->fresh())), $summary($order));
        $this->assertCount(2, $summary($order)['refunds']);

        $legacy = $this->order(status: 'Refunded', orderId: 2);
        $this->assertSame($expected($service->history($legacy->fresh())), $summary($legacy));
    }

    public function test_each_returned_item_line_is_its_own_return_request(): void
    {
        $order = $this->order(customerId: 5);
        DB::connection('tenant')->table('order_items')->insert([
            'id' => 50, 'store_id' => self::STORE, 'order_id' => $order->id, 'product_id' => 1, 'quantity' => 3, 'price' => 20,
        ]);
        $returns = app(OrderReturnService::class);

        // As on BigCommerce: one submission, one return request per item line,
        // each with the same reason, action and comments.
        $requests = $returns->createRequestsForShopper($order, 11, [
            'items'        => [['orderItemId' => 1, 'quantity' => 2], ['orderItemId' => 50, 'quantity' => 1], ['orderItemId' => 50, 'quantity' => 0]],
            'reason'       => 'Received wrong product',
            'returnAction' => 'Repair',
            'comments'     => 'Box was damaged',
        ]);

        $this->assertCount(2, $requests);
        $this->assertNotSame($requests[0]->id, $requests[1]->id);
        $this->assertSame(2, ReturnRequest::where('order_id', $order->id)->count());
        foreach ($requests as $request) {
            $this->assertCount(1, $request->items);
            $this->assertSame('Pending', $request->status);
            $this->assertSame('Received wrong product', $request->reason);
            $this->assertSame('Repair', $request->returnAction);
            $this->assertSame('Box was damaged', $request->comments);
        }
        $this->assertSame([1, 2], [$requests[0]->items->first()->order_item_id, $requests[0]->items->first()->quantity]);
        $this->assertSame([50, 1], [$requests[1]->items->first()->order_item_id, $requests[1]->items->first()->quantity]);

        // Each request has its own status.
        $returns->update($requests[0], ['status' => 'Request Rejected', 'notifyCustomer' => false]);
        $this->assertSame('Pending', $requests[1]->fresh()->status);
        $form = collect($returns->returnable($order->fresh())['items'])->keyBy('orderItemId');
        $this->assertSame(2, $form[1]['quantityReturnable']);
        $this->assertSame(2, $form[50]['quantityReturnable']);
    }

    public function test_return_items_have_a_full_image_url(): void
    {
        config(['filesystems.disks.s3.url' => 'https://cdn.example.test', 'filesystems.disks.s3.region' => 'us-east-2', 'filesystems.disks.s3.bucket' => 'test']);
        \Illuminate\Support\Facades\Storage::forgetDisk('s3');
        $order = $this->order(customerId: 5);
        $returns = app(OrderReturnService::class);
        $images = DB::connection('tenant')->table('product_images');

        // No image: null, not an empty string.
        $this->assertNull($returns->returnable($order)['items'][0]['imageUrl']);

        $images->insert(['id' => 1, 'product_id' => 1, 'store_id' => self::STORE, 'path' => '4/product_images/1/second.jpg', 'is_primary' => 0]);
        $images->insert(['id' => 2, 'product_id' => 1, 'store_id' => self::STORE, 'path' => '4/product_images/1/primary.jpg', 'is_primary' => 1]);
        $url = 'https://cdn.example.test/4/product_images/1/primary.jpg';

        $this->assertSame($url, $returns->returnable($order->fresh())['items'][0]['imageUrl']);

        // Older whole-order request (no item lines).
        $legacy = ReturnRequest::create(['store_id' => self::STORE, 'order_id' => $order->id, 'user_id' => 11, 'status' => 'Request Rejected']);
        $this->assertSame($url, $returns->present($legacy->fresh(), true)['items'][0]['imageUrl']);

        $request = $returns->createForShopper($order->fresh(), 11, [
            'items' => [['orderItemId' => 1, 'quantity' => 1]], 'reason' => 'Received wrong product',
        ]);
        $item = $returns->present($request->fresh(), true)['items'][0];
        $this->assertSame($url, $item['imageUrl']);
        // `image` keeps the stored value.
        $this->assertSame('4/product_images/1/second.jpg', $item['image']);

        // A stored absolute URL is returned as it is.
        DB::connection('tenant')->table('product_images')->where('id', 2)->update(['url' => 'https://img.example.test/a.jpg']);
        $this->assertSame('https://img.example.test/a.jpg', $returns->present($request->fresh())['items'][0]['imageUrl']);
    }

    public function test_dashboard_return_items_link_to_the_product_page(): void
    {
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('central');
        Schema::connection('central')->create('stores', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('legacy_store_id')->nullable();
            $t->string('base_url')->nullable();
            $t->timestamps();
        });
        DB::connection('central')->table('stores')->insert(['id' => 2, 'legacy_store_id' => self::STORE, 'base_url' => 'shop.example.test/']);

        $order = $this->order(customerId: 5);
        $returns = app(OrderReturnService::class);
        $legacy = ReturnRequest::create(['store_id' => self::STORE, 'order_id' => $order->id, 'user_id' => 11, 'status' => 'Request Rejected']);
        $request = $returns->createForShopper($order->fresh(), 11, [
            'items' => [['orderItemId' => 1, 'quantity' => 1]], 'reason' => 'Received wrong product',
        ]);
        $urlOf = fn (ReturnRequest $return) => $returns->present($return->fresh())['items'][0]['productUrl'];

        // No page: null, not a link to the home page.
        $this->assertNull($urlOf($request));

        DB::connection('tenant')->table('product_seo')->insert(['product_id' => 1, 'store_id' => self::STORE, 'product_url' => '/blue-shirt/']);
        $this->assertSame('https://shop.example.test/blue-shirt/', $urlOf($request));
        $this->assertSame('https://shop.example.test/blue-shirt/', $urlOf($legacy));

        $http = \Illuminate\Http\Request::create('/', 'GET');
        $http->headers->set('storeId', (string) self::STORE);
        $this->app->instance('request', $http);
        $rows = app(\App\Http\Controllers\api\Admin\OrderReturnController::class)->index($http)->getData(true)['data'];
        $this->assertSame('https://shop.example.test/blue-shirt/', $rows[0]['items'][0]['productUrl']);

        // The storefront response is unchanged.
        $this->assertArrayNotHasKey('productUrl', $returns->present($request->fresh(), true)['items'][0]);
    }

    public function test_item_level_return_then_issue_refund(): void
    {
        $order = $this->order(customerId: 5);
        $returns = app(OrderReturnService::class);

        $form = $returns->returnable($order);
        $this->assertTrue($form['isReturnable']);
        $this->assertSame(2, $form['items'][0]['quantityReturnable']);
        $this->assertContains('Received wrong product', $form['returnReasons']);

        $this->assertValidationFails(fn () => $returns->createForShopper($order, 11, [
            'items' => [['orderItemId' => 1, 'quantity' => 1]], 'reason' => 'Not a configured reason',
        ]), 'reason');

        $returnRequest = $returns->createForShopper($order, 11, [
            'items'        => [['orderItemId' => 1, 'quantity' => 1]],
            'reason'       => 'Received wrong product',
            'returnAction' => 'Repair',
            'comments'     => 'Box was damaged',
        ]);
        $this->assertSame('Pending', $returnRequest->status);
        $this->assertSame(1, $returns->returnable($order)['items'][0]['quantityReturnable']);
        $this->assertValidationFails(fn () => $returns->createForShopper($order, 11, [
            'items' => [['orderItemId' => 1, 'quantity' => 2]], 'reason' => 'Received wrong product',
        ]), 'items.0.quantity');

        $returns->update($returnRequest, ['status' => 'Received', 'staffNotes' => 'Checked in', 'notifyCustomer' => false]);
        $detail = $returns->present($returnRequest->fresh());
        $this->assertSame('Received', $detail['status']);
        $this->assertSame('Checked in', $detail['staffNotes']);
        $this->assertSame([['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 1]], $detail['suggestedRefundItems']);

        // As on BigCommerce, a refund leaves the return status alone...
        app(OrderRefundService::class)->create($order, [
            'items'           => [['itemType' => 'ORDER', 'amount' => 1]],
            'returnRequestId' => $returnRequest->id,
            'payments'        => [['providerId' => 'custom', 'amount' => 1]],
        ]);
        $this->assertSame('Received', $returnRequest->fresh()->status);

        // ...unless markReturnRefunded is sent.
        app(OrderRefundService::class)->create($order->fresh(), [
            'items'              => $detail['suggestedRefundItems'],
            'returnRequestId'    => $returnRequest->id,
            'markReturnRefunded' => true,
            'payments'           => [['providerId' => 'stripe', 'amount' => 100.01]],
        ]);

        $returnRequest = ReturnRequest::with('items')->find($returnRequest->id);
        $this->assertSame('Item(s) Refunded', $returnRequest->status);
        $this->assertSame(1, $returnRequest->items->first()->refunded_quantity);
        $this->assertCount(2, $returns->present($returnRequest, true)['refunds']);
        $this->assertArrayNotHasKey('staffNotes', $returns->present($returnRequest, true));

        // Rejected requests release their units.
        $returns->update($returnRequest, ['status' => 'Request Rejected', 'notifyCustomer' => false]);
        $this->assertSame(2, $returns->returnable($order)['items'][0]['quantityReturnable']);
    }

    public function test_returns_need_a_shipped_order_and_enabled_returns(): void
    {
        $order = $this->order(status: 'Awaiting Fulfillment');
        $this->assertFalse(app(OrderReturnService::class)->returnable($order)['isReturnable']);

        DB::connection('tenant')->table('return_settings')->insert([
            'store_id' => self::STORE, 'returns_enabled' => 0, 'use_default_reasons_actions' => 1, 'allow_store_credits' => 1,
            'notify_new_return' => 1, 'notify_customer_confirmation' => 1, 'notify_status_change' => 1,
        ]);
        $shipped = $this->order(status: 'Shipped', orderId: 2);
        $form = app(OrderReturnService::class)->returnable($shipped);
        $this->assertFalse($form['isReturnable']);
        $this->assertSame('Returns are not enabled for this store.', $form['notReturnableReason']);
    }

    /** BigCommerce offers returns on Shipped and Completed orders only. */
    public function test_only_shipped_and_completed_orders_can_be_returned(): void
    {
        $expected = [
            'Shipped' => true, 'Completed' => true,
            'Partially Shipped' => false, 'Partially Refunded' => false, 'Refunded' => false,
            'Awaiting Payment' => false, 'Awaiting Shipment' => false, 'Cancelled' => false,
        ];
        $order = $this->order(status: 'Shipped');
        foreach ($expected as $status => $returnable) {
            $order->status = $status;
            $form = app(OrderReturnService::class)->returnable($order);
            $this->assertSame($returnable, $form['isReturnable'], $status);
        }
        $order->status = 'Partially Refunded';
        $this->assertSame(
            'Items of a refunded order cannot be returned.',
            app(OrderReturnService::class)->returnable($order)['notReturnableReason']
        );
    }

    /** Settings > Returns, as on BigCommerce. */
    public function test_return_settings_rules(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config(['database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('central');
        Schema::connection('central')->create('stores', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('legacy_store_id')->nullable();
            $t->string('name')->nullable();
            $t->string('base_url')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
        });
        DB::connection('central')->table('stores')->insert(['id' => 2, 'legacy_store_id' => self::STORE, 'name' => 'Test Store', 'base_url' => 'https://shop.example.test']);
        Schema::connection('tenant')->create('logos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('logo_url')->nullable();
            $t->timestamps();
        });
        $misc =\Mockery::mock(\App\Services\StoreMiscellaneousSettings::class);
        $misc->shouldReceive('adminNotificationEmail')->andReturn('owner@example.test');
        $this->app->instance(\App\Services\StoreMiscellaneousSettings::class, $misc);

        $settings = [
            'store_id' => self::STORE, 'returns_enabled' => 1,
            'return_reasons' => json_encode(['Too small']), 'return_actions' => json_encode(['Exchange', 'Store credit']),
            'use_default_reasons_actions' => 0, 'allow_store_credits' => 0,
            'notify_new_return' => 1, 'notify_customer_confirmation' => 0, 'notify_status_change' => 0,
        ];
        DB::connection('tenant')->table('return_settings')->insert($settings);
        $order = $this->order(customerId: 5);
        $returns = app(OrderReturnService::class);

        // Own lists (defaults off); "Store credit" action hidden when store credits are off.
        $form = $returns->returnable($order);
        $this->assertSame(['Too small'], $form['returnReasons']);
        $this->assertSame(['Exchange'], $form['returnActions']);

        $returnRequest = $returns->createForShopper($order, 11, ['items' => [['orderItemId' => 1, 'quantity' => 1]], 'reason' => 'Too small']);

        // "Send me an email when I receive a new return request".
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\ReturnRequestedAdminMail::class, fn ($mail) => $mail->hasTo('owner@example.test'));

        // "Allow Store Credits?" off: no store credit for returned items, but
        // still available for an ordinary refund.
        $service = app(OrderRefundService::class);
        $forReturn = collect($service->quote($order, ['items' => [['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 1]], 'returnRequestId' => $returnRequest->id])['refundMethods'])->keyBy('providerId');
        $this->assertFalse($forReturn['storecredit']['isAvailable']);
        $this->assertStringContainsString('Settings > Returns', $forReturn['storecredit']['unavailableReason']);
        $plain = collect($service->quote($order, ['items' => [['itemType' => 'PRODUCT', 'itemId' => 1, 'quantity' => 1]]])['refundMethods'])->keyBy('providerId');
        $this->assertTrue($plain['storecredit']['isAvailable']);

        // Defaults ticked: the default lists apply.
        DB::connection('tenant')->table('return_settings')->update(['use_default_reasons_actions' => 1, 'allow_store_credits' => 1, 'notify_new_return' => 0]);
        $form = $returns->returnable($order);
        $this->assertContains('Received wrong product', $form['returnReasons']);
        $this->assertSame(['Repair', 'Replacement', 'Store credit'], $form['returnActions']);
    }

    /** Clearing the instructions box saves "no instructions". */
    public function test_return_instructions_can_be_cleared(): void
    {
        $save = function (array $input) {
            $request = \Illuminate\Http\Request::create('/', 'POST', $input);
            $request->headers->set('storeId', (string) self::STORE);
            $this->app->instance('request', $request);

            return app(\App\Http\Controllers\api\Admin\ReturnSettingController::class)->saveSettings($request)->getData(true);
        };

        $this->assertSame('Pack it well.', $save(['returnsEnabled' => true, 'returnInstructions' => 'Pack it well.'])['data']['returnInstructions']);
        // Not sent: kept. Sent empty (null after ConvertEmptyStringsToNull): cleared.
        $this->assertSame('Pack it well.', $save(['returnsEnabled' => true])['data']['returnInstructions']);
        $this->assertNull($save(['returnsEnabled' => true, 'returnInstructions' => null])['data']['returnInstructions']);
    }

    /** Archiving an order soft deletes it; its return keeps the order number and customer. */
    public function test_return_of_an_archived_order_still_shows_the_order(): void
    {
        $order = $this->order(customerId: 5);
        $return = app(OrderReturnService::class)->createForShopper($order, 11, [
            'items' => [['orderItemId' => 1, 'quantity' => 1]], 'reason' => 'Received wrong product',
        ]);
        $controller = app(\App\Http\Controllers\api\Admin\OrderReturnController::class);
        $request = function (string $method, array $data = []) {
            $request = \Illuminate\Http\Request::create('/', $method, $data);
            $request->headers->set('storeId', (string) self::STORE);
            $this->app->instance('request', $request);

            return $request;
        };

        $before = $controller->index($request('GET'))->getData(true)['data'][0];
        $this->assertFalse($before['orderArchived']);
        $this->assertCount(1, $before['suggestedRefundItems']);

        $order->delete();

        foreach ([[], ['keyword' => $order->order_number], ['keyword' => 'Buyer']] as $query) {
            $rows = $controller->index($request('GET', $query))->getData(true)['data'];
            $this->assertCount(1, $rows);
            $this->assertSame($order->order_number, $rows[0]['orderNumber']);
            $this->assertSame($before['customer'], $rows[0]['customer']);
            $this->assertTrue($rows[0]['orderArchived']);
            // Restore the order before refunding it.
            $this->assertSame([], $rows[0]['suggestedRefundItems']);
        }
        $this->assertCount(0, $controller->index($request('GET', ['keyword' => 'nobody']))->getData(true)['data']);

        $request('GET');
        $this->assertSame($order->order_number, $controller->show($return->id)->getData(true)['data']['orderNumber']);
        $updated = $controller->update($request('PATCH', ['status' => 'Received', 'notifyCustomer' => false]), $return->id)->getData(true)['data'];
        $this->assertSame('Received', $updated['status']);
        $this->assertSame($order->order_number, $updated['orderNumber']);
    }

    /** Deleting a return removes it and its items, keeps its refund, and never touches another store's return. */
    public function test_deleting_returns_keeps_refunds_and_other_stores(): void
    {
        $tenant = DB::connection('tenant');
        $row = ['order_id' => 1, 'user_id' => 11, 'status' => 'Pending'];
        $own = $tenant->table('return_requests')->insertGetId(['store_id' => self::STORE] + $row);
        $other = $tenant->table('return_requests')->insertGetId(['store_id' => self::STORE + 1] + $row);
        $tenant->table('return_request_items')->insert(['return_request_id' => $own, 'store_id' => self::STORE, 'order_item_id' => 1, 'quantity' => 1, 'refunded_quantity' => 1]);
        $refund = OrderRefund::create(['store_id' => self::STORE, 'order_id' => 1, 'return_request_id' => $own, 'total_amount' => 10]);

        $request = \Illuminate\Http\Request::create('/', 'DELETE', ['ids' => [$own, $other]]);
        $request->headers->set('storeId', (string) self::STORE);
        $this->app->instance('request', $request);
        $response = app(\App\Http\Controllers\api\Admin\OrderReturnController::class)->destroy($request)->getData(true);

        $this->assertSame([$own], $response['data']['deletedIds']);
        $this->assertSame([$other], $tenant->table('return_requests')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(0, $tenant->table('return_request_items')->count());
        $this->assertNull($refund->fresh()->return_request_id);
    }

    // ---------------------------------------------------------------------

    private function assertValidationFails(callable $callback, string $key): void
    {
        try {
            $callback();
            $this->fail("Expected a validation error on $key.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    /**
     * Order like BigCommerce order 209: 2 x 100.01, shipping 100 + handling
     * 10, total 310.02, paid by Stripe.
     */
    private function order(
        ?int $customerId = null,
        string $status = 'Shipped',
        string $paymentStatus = 'completed',
        float $total = 310.02,
        int $orderId = 1,
    ): Order {
        $db = DB::connection('tenant');
        $db->table('billing_information')->insert([
            'id' => $orderId, 'store_id' => self::STORE, 'first_name' => 'QA', 'last_name' => 'Buyer', 'email' => "qa{$orderId}@example.test",
            'shipping_data' => json_encode(['total_charge' => 110, 'handling_fee' => 10, 'shipping_charge' => 100]),
        ]);
        $db->table('orders')->insert([
            'id' => $orderId, 'store_id' => self::STORE, 'customer_id' => $customerId, 'user_id' => 11, 'status' => $status, 'is_draft' => 0,
            'order_number' => (string) (600200 + $orderId), 'billing_information_id' => $orderId, 'shipping_cost' => 110,
            'total_amount' => $total, 'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (!$db->table('products')->where('id', 1)->exists()) {
            $db->table('products')->insert(['id' => 1, 'store_id' => self::STORE, 'name' => 'Able Brewing System', 'sku' => 'ABS', 'current_stock' => 5, 'track_inventory' => 1]);
        }
        $db->table('order_items')->insert(['id' => $orderId, 'store_id' => self::STORE, 'order_id' => $orderId, 'product_id' => 1, 'quantity' => 2, 'price' => 100.01]);
        $db->table('payments')->insert([
            'order_id' => $orderId, 'stripe_session_id' => 'pi_test', 'payment_status' => $paymentStatus, 'amount' => $total, 'stripe_currency' => 'USD',
        ]);
        if ($customerId && !$db->table('customers')->where('id', $customerId)->exists()) {
            $db->table('customers')->insert(['id' => $customerId, 'store_id' => self::STORE, 'name' => 'QA Buyer', 'email' => 'qa@example.test', 'store_credit' => 0]);
        }

        return Order::findOrFail($orderId);
    }

    private function createSchema(): void
    {
        $schema = Schema::connection('tenant');
        $schema->create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->boolean('is_draft')->default(false);
            $t->string('order_number')->nullable();
            $t->unsignedBigInteger('billing_information_id')->nullable();
            $t->decimal('shipping_cost', 16, 6)->nullable();
            $t->decimal('total_amount', 18, 6)->nullable();
            $t->string('currency_code', 3)->nullable();
            $t->string('currency_symbol', 10)->nullable();
            $t->decimal('exchange_rate', 15, 6)->nullable();
            $t->string('channel')->nullable();
            $t->text('billing_address')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedInteger('quantity');
            $t->decimal('price', 15, 6)->nullable();
            $t->timestamps();
        });
        $schema->create('products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('name')->nullable();
            $t->string('sku')->nullable();
            $t->integer('current_stock')->default(0);
            $t->boolean('track_inventory')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('product_seo', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('product_url')->nullable();
            $t->timestamps();
        });
        $schema->create('product_images', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('url')->nullable();
            $t->string('path')->nullable();
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
        });
        $schema->create('payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('stripe_session_id')->nullable();
            $t->string('payment_status')->nullable();
            $t->decimal('amount', 16, 6)->nullable();
            $t->string('stripe_account_id')->nullable();
            $t->boolean('stripe_livemode')->nullable();
            $t->string('stripe_currency', 3)->nullable();
            $t->string('payment_method', 50)->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });
        $schema->create('customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->decimal('store_credit', 10, 2)->nullable();
            $t->timestamps();
        });
        $schema->create('billing_information', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('company_name')->nullable();
            $t->string('email')->nullable();
            $t->string('address_line_1')->nullable();
            $t->string('address_line_2')->nullable();
            $t->string('city')->nullable();
            $t->string('state')->nullable();
            $t->string('zip')->nullable();
            $t->string('country')->nullable();
            $t->string('payment_method')->nullable();
            $t->text('shipping_data')->nullable();
            $t->timestamps();
        });
        $schema->create('order_timelines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('store_id');
            $t->string('event_type');
            $t->string('title');
            $t->text('details')->nullable();
            $t->string('icon')->nullable();
            $t->timestamps();
        });
        $schema->create('inventory_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->boolean('auto_adjust_stock_on_refund_cancel')->default(false);
            $t->timestamps();
        });
        $schema->create('return_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->boolean('returns_enabled')->default(false);
            $t->text('return_instructions')->nullable();
            $t->text('return_reasons')->nullable();
            $t->text('return_actions')->nullable();
            $t->boolean('use_default_reasons_actions')->default(true);
            $t->boolean('allow_store_credits')->default(false);
            $t->boolean('notify_new_return')->default(true);
            $t->boolean('notify_customer_confirmation')->default(true);
            $t->boolean('notify_status_change')->default(true);
            $t->timestamps();
        });
        $schema->create('return_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('reason')->nullable();
            $t->string('returnAction')->nullable();
            $t->string('comments')->nullable();
            $t->string('status')->nullable();
            $t->boolean('is_submit')->default(false);
            $t->timestamps();
        });

        (require base_path('database/migrations/tenant/2026_12_18_000001_create_order_refunds_and_return_items_tables.php'))->up();
    }
}

class FakeStripeRefundGateway extends StripeRefundGateway
{
    public array $refunds = [];
    public array $voids = [];
    public bool $decline = false;

    public function refund(\App\Models\Payment $payment, int $minorAmount, string $idempotencyKey, array $metadata = []): string
    {
        if ($this->decline) {
            throw new \RuntimeException('Your card was declined (card_declined).');
        }
        $this->refunds[] = [$minorAmount, $payment->stripe_session_id];

        return 're_test_' . count($this->refunds);
    }

    public function void(\App\Models\Payment $payment, string $idempotencyKey): string
    {
        $this->voids[] = $payment->stripe_session_id;

        return $payment->stripe_session_id;
    }
}
