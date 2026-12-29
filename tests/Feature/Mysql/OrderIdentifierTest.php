<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Admin\OrderTrackingImportController;
use App\Http\Controllers\api\Admin\RealtimeController;
use App\Http\Controllers\api\Web\CustomerMessageController;
use App\Http\Controllers\api\Web\OrderController;
use App\Http\Controllers\api\Web\OrderItemController;
use App\Http\Controllers\api\Web\ShipmentController;
use App\Http\Controllers\api\Web\StripePaymentController;
use App\Http\Resources\MyOrderResource;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ReturnRequestResource;
use App\Http\Resources\ShipmentResource;
use App\Models\Order;
use App\Models\User;
use App\Services\TenantCredentialResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\Stripe;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\MysqlIntegrationTestCase;

/**
 * Public order identifier: placed orders are identified by order_number,
 * drafts by their internal orders.id. orders.id stays the key of every
 * relation. Dashboard actions are invoked directly (auth and permission
 * middleware are not exercised), with the store resolved as the
 * store.hash middleware does.
 *
 * Fixture (store 4 unless noted). Internal ids are chosen so identifiers
 * collide across types:
 *  - placed P: id 50, order number "1001"
 *  - placed Q: id 7,  order number "3"
 *  - draft  D: id 3   (no number)  -> "3" matches Q's number and D's id
 *  - store 5 placed X: id 60, order number "2002"
 *
 * @group mysql
 */
class OrderIdentifierTest extends MysqlIntegrationTestCase
{
    private const STORE_HASH = 'store-abcdefghijkl';
    private const STORE_ID = 4;
    private const OTHER_STORE_ID = 5;

    private FakeStripeHttpClient $stripeApi;
    private User $admin;
    private User $shopper;
    private int $customerId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.connect.connect_enabled' => false,
            'services.stripe.connect.dynamic_settings_enabled' => false,
            'services.stripe.secret' => 'sk_test_legacy_platform',
            'services.stripe.key' => 'pk_test_legacy_platform',
            'app.debug' => false,
            'mail.admin_notification_address' => null,
        ]);
        Mail::fake();
        Event::fake([\App\Events\ShipmentCreated::class, \App\Events\RealtimeStatsUpdated::class]);

        DB::connection('central')->table('stores')->insert([
            ['id' => 1, 'store_hash' => self::STORE_HASH, 'legacy_store_id' => self::STORE_ID, 'name' => 'Store A', 'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'store_hash' => 'store-mnopqrstuvwx', 'legacy_store_id' => self::OTHER_STORE_ID, 'name' => 'Store B', 'provisioning_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $store = DB::connection('central')->table('stores')->where('id', 1)->first();
        $resolver = Mockery::mock(TenantCredentialResolver::class);
        $resolver->shouldReceive('connectByStoreHash')->andReturn($store);
        $resolver->shouldReceive('disconnect')->zeroOrMoreTimes();
        $this->app->instance(TenantCredentialResolver::class, $resolver);

        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID,
            'miscellaneous' => json_encode(['startingOrderNumber' => '1005']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('currencies')->insert([
            'store_id' => self::STORE_ID, 'code' => 'USD', 'name' => 'USD', 'symbol' => '$',
            'exchange_rate' => 1, 'decimal_places' => 2, 'enabled' => true,
            'is_default' => true, 'is_transactional' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->productId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Widget', 'price' => 25.00,
            'current_stock' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->customerId = DB::table('customers')->insertGetId([
            'store_id' => self::STORE_ID, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $adminId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Admin', 'email' => 'admin@example.test',
            'password' => bcrypt('secret123'), 'userRole' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shopperId = DB::table('users')->insertGetId([
            'store_id' => self::STORE_ID, 'customer_id' => $this->customerId, 'name' => 'Ada Lovelace',
            'email' => 'ada@example.test', 'password' => bcrypt('secret123'), 'userRole' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->admin = User::findOrFail($adminId);
        $this->shopper = User::findOrFail($shopperId);

        $this->order(50, self::STORE_ID, '1001', userId: $shopperId);
        $this->order(7, self::STORE_ID, '3', userId: $shopperId);
        $this->order(3, self::STORE_ID, null, draft: true, userId: $shopperId);
        $this->order(60, self::OTHER_STORE_ID, '2002');

        $this->stripeApi = new FakeStripeHttpClient();
        ApiRequestor::setHttpClient($this->stripeApi);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Stripe::setApiKey(null);
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Resources and identifier rules
    // ---------------------------------------------------------------

    public function test_order_resource_returns_the_order_number_as_id_and_the_draft_id_for_drafts(): void
    {
        $placed = (new OrderResource(Order::findOrFail(50)))->resolve();
        $this->assertSame('1001', $placed['id']);
        $this->assertSame('1001', $placed['orderNumber']);
        $this->assertFalse($placed['isDraft']);

        $draft = (new OrderResource(Order::findOrFail(3)))->resolve();
        $this->assertSame(3, $draft['id']);
        $this->assertNull($draft['orderNumber']);
        $this->assertTrue($draft['isDraft']);

        $mine = (new MyOrderResource(Order::with('items.product.images')->findOrFail(50)))->resolve();
        $this->assertSame('1001', $mine['id']);
        $this->assertSame('1001', $mine['order_number']);
    }

    public function test_lookups_never_mix_identifier_types_or_stores(): void
    {
        $base = fn () => Order::where('store_id', self::STORE_ID);

        $this->assertSame(50, $base()->whereOrderNumber('1001')->value('id'));
        $this->assertSame(50, $base()->whereOrderNumber(1001)->value('id'), 'Numeric input is accepted.');
        $this->assertSame(50, $base()->whereOrderNumber(' 1001 ')->value('id'));
        $this->assertNull($base()->whereOrderNumber('50')->value('id'), 'An internal id is not an order number.');
        $this->assertNull($base()->whereOrderNumber('2002')->value('id'), 'Another store\'s order number.');
        $this->assertNull($base()->whereOrderNumber('')->value('id'));
        $this->assertNull($base()->whereOrderNumber(['1001'])->value('id'));

        $this->assertSame(3, $base()->whereDraftId('3')->value('id'));
        $this->assertNull($base()->whereDraftId('7')->value('id'), 'A placed order is not a draft.');
        $this->assertNull($base()->whereDraftId('3abc')->value('id'));
    }

    // ---------------------------------------------------------------
    // Order detail (shared by drafts and placed orders)
    // ---------------------------------------------------------------

    public function test_order_detail_defaults_to_placed_order_number_and_requires_draft_hint(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $controller = app(OrderController::class);

        $ok = $controller->show($this->request('GET', '/orders/show-order/1001'), '1001');
        $this->assertSame(200, $ok->status(), $ok->getContent());
        $this->assertSame('1001', $ok->getData(true)['data']['id']);

        // Internal id of a placed order, another store's number, garbage: 404.
        foreach (['50', '2002', 'nope'] as $identifier) {
            $this->assertSame(404, $controller->show($this->request('GET', '/x'), $identifier)->status(), $identifier);
        }

        // "3" is order Q's number AND draft D's id. No hint means placed.
        $placed = $controller->show($this->request('GET', '/x'), '3');
        $this->assertSame(200, $placed->status());
        $this->assertSame('3', $placed->getData(true)['data']['id']);
        $this->assertSame(3, $controller->show($this->request('GET', '/x?isDraft=1'), '3')->getData(true)['data']['id']);
        $this->assertSame('3', $controller->show($this->request('GET', '/x?isDraft=0'), '3')->getData(true)['data']['id']);
        $this->assertSame(422, $controller->show($this->request('GET', '/x?isDraft=maybe'), '3')->status());
        $this->order(4, self::STORE_ID, null, draft: true, userId: $this->shopper->id);
        $this->assertSame(404, $controller->show($this->request('GET', '/x'), '4')->status(), 'A draft ID is not a public order number.');
        $this->assertSame(4, $controller->show($this->request('GET', '/x?isDraft=1'), '4')->getData(true)['data']['id']);

        // A hint never falls back to the other identifier type.
        $this->assertSame(404, $controller->show($this->request('GET', '/x?isDraft=1'), '1001')->status());
        $this->assertSame(404, $controller->show($this->request('GET', '/x?isDraft=0'), '50')->status());
    }

    public function test_customer_order_history_and_storefront_detail_use_the_order_number(): void
    {
        $this->actingAs($this->shopper, 'sanctum');
        $controller = app(OrderController::class);

        $list = $controller->myOrdersList($this->request('GET', '/orders/my-orders-list'))->getData(true)['data'];
        $this->assertEqualsCanonicalizing(['1001', '3'], array_column($list, 'id'));
        $this->assertSame(array_column($list, 'orderNumber'), array_column($list, 'id'));

        // Storefront show/{id}: the customer's own placed order by number.
        $show = $controller->show($this->request('GET', '/orders/show/1001'), '1001');
        $this->assertSame(200, $show->status());
        $this->assertSame('1001', $show->getData(true)['data']['id']);
        $this->assertSame(404, $controller->show($this->request('GET', '/x'), '50')->status());

        $mine = app(\App\Http\Controllers\api\Admin\CustomerController::class)
            ->myOrders($this->request('GET', '/customers/my-orders'))->getData(true)['orders'];
        $this->assertEqualsCanonicalizing(['1001', '3'], array_column($mine, 'id'));

        $itemsController = app(OrderItemController::class);
        $placedItems = $itemsController->webIndex($this->request('GET', '/x'), '3')->getData(true);
        $this->assertTrue($placedItems['status']);
        $this->assertSame('3', $placedItems['orderId']);
        $this->assertSame(1, count($placedItems['data']), 'Omitted isDraft resolves the placed order number.');
        $draftItems = $itemsController->webIndex($this->request('GET', '/x?isDraft=1'), '3')->getData(true);
        $this->assertTrue($draftItems['status']);
        $this->assertSame(3, $draftItems['orderId']);
        $this->assertCount(1, $draftItems['data'], 'Draft internal IDs require isDraft=1.');
        $this->assertSame(404, $itemsController->webIndex($this->request('GET', '/x'), '50')->status());
    }

    // ---------------------------------------------------------------
    // Status, notes, timeline, items, customer
    // ---------------------------------------------------------------

    public function test_status_update_resolves_by_order_number_and_keeps_internal_relations(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $controller = app(OrderController::class);

        $response = $controller->updateOrderStatus($this->request('PATCH', '/x', ['status' => 'Completed']), '1001');
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertSame('1001', $response->getData(true)['data']['id']);
        $this->assertSame('Completed', DB::table('orders')->where('id', 50)->value('status'));
        $this->assertSame(1, DB::table('order_timelines')->where('order_id', 50)->where('event_type', 'status_changed')->count());

        // orders.id 7 is order "3": its internal id must not reach order 7...
        $this->assertSame(404, $controller->updateOrderStatus($this->request('PATCH', '/x', ['status' => 'Shipped']), '7')->status());
        // ...and another store's order is unreachable.
        $this->assertSame(404, $controller->updateOrderStatus($this->request('PATCH', '/x', ['status' => 'Shipped']), '2002')->status());
        $this->assertSame('Awaiting Payment', DB::table('orders')->where('id', 60)->value('status'));
        $this->assertSame('Awaiting Payment', DB::table('orders')->where('id', 7)->value('status'));
    }

    public function test_notes_timeline_items_and_customer_lookup_use_the_public_id(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $controller = app(OrderController::class);

        $added = $controller->addOrderNote($this->request('POST', '/x', ['note' => 'Call first']), '1001');
        $this->assertSame(200, $added->status(), $added->getContent());
        $this->assertSame(50, (int) DB::table('order_notes')->value('order_id'));

        $draftNote = $controller->addOrderNote($this->request('POST', '/x?isDraft=1', ['note' => 'Draft note']), '3');
        $this->assertSame(200, $draftNote->status());
        $this->assertSame(1, DB::table('order_notes')->where('order_id', 3)->count());
        $placedNote = $controller->addOrderNote($this->request('POST', '/x', ['note' => 'Placed order note']), '3');
        $this->assertSame(200, $placedNote->status());
        $this->assertSame(1, DB::table('order_notes')->where('order_id', 7)->count());
        $this->assertSame(1, DB::table('order_notes')->where('order_id', 3)->count());

        $notes = $controller->getOrderNotes($this->request('GET', '/x'), '1001')->getData(true)['data'];
        $this->assertCount(1, $notes);

        DB::table('order_timelines')->insert(['order_id' => 50, 'store_id' => self::STORE_ID, 'event_type' => 'order_created', 'title' => 'Order created', 'created_at' => now(), 'updated_at' => now()]);
        $timeline = $controller->getOrderTimeline($this->request('GET', '/x'), '1001')->getData(true)['data'];
        $this->assertSame('1001', $timeline['order_id']);
        $this->assertSame('1001', $timeline['order_number']);
        $this->assertCount(1, $timeline['timeline']);
        $this->assertSame(404, $controller->getOrderTimeline($this->request('GET', '/x'), '50')->status());

        $items = app(OrderItemController::class)->index($this->request('GET', '/x'), '1001')->getData(true)['data'];
        $this->assertCount(1, $items);
        $added = app(OrderItemController::class)->store($this->request('POST', '/x?isDraft=1', ['product_id' => $this->productId, 'quantity' => 2]), '3');
        $this->assertSame(200, $added->status(), $added->getContent());
        $this->assertSame(2, DB::table('order_items')->where('order_id', 3)->count(), 'Added to the draft (internal key).');
        $this->assertSame(1, DB::table('order_items')->where('order_id', 7)->count(), 'Order "3" is untouched.');
        $this->assertSame(404, app(OrderItemController::class)->index($this->request('GET', '/x'), '2002')->status());

        $customer = $controller->getCustomerByOrder($this->request('GET', '/x'), '1001');
        $this->assertSame(200, $customer->status());
        $this->assertSame(404, $controller->getCustomerByOrder($this->request('GET', '/x'), '50')->status());
    }

    // ---------------------------------------------------------------
    // Draft edits and placing a draft
    // ---------------------------------------------------------------

    public function test_draft_update_uses_the_query_hint_and_placing_it_assigns_an_order_number(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $controller = app(OrderController::class);

        // No hint means placed order number, even when a draft has the same id.
        $placed = $controller->updateFromDashboard($this->request('PUT', '/x', ['comments' => 'placed changed']), '3');
        $this->assertSame(200, $placed->status(), $placed->getContent());
        $this->assertSame('placed changed', DB::table('orders')->where('id', 7)->value('comments'));
        $this->assertNull(DB::table('orders')->where('id', 3)->value('comments'));

        // The body isDraft=false places the draft; ?isDraft=1 selects it.
        $placed = $controller->updateFromDashboard($this->request('PUT', '/x?isDraft=1', ['isDraft' => false]), '3');
        $this->assertSame(200, $placed->status(), $placed->getContent());
        $row = DB::table('orders')->where('id', 3)->first();
        $this->assertSame(0, (int) $row->is_draft);
        $this->assertSame('1005', $row->order_number);
        $this->assertSame('1005', $placed->getData(true)['data']['id']);
        $this->assertSame(1, DB::table('order_items')->where('order_id', 3)->count(), 'Items keep the internal key.');
    }

    public function test_draft_delete_only_matches_a_draft_internal_id(): void
    {
        $controller = app(OrderController::class);
        $this->request('DELETE', '/x');

        // The storefront route is auth:sanctum; another user's draft is not found.
        $this->actingAs($this->admin, 'sanctum');
        try {
            $controller->deleteDraftOrder('3');
            $this->fail('Only the shopper who owns the draft may delete it.');
        } catch (ModelNotFoundException) {
        }

        $this->actingAs($this->shopper, 'sanctum');
        try {
            $controller->deleteDraftOrder('50');
            $this->fail('A placed order must not be deletable as a draft.');
        } catch (ModelNotFoundException) {
        }
        $this->assertSame(200, $controller->deleteDraftOrder('3')->status());
        $this->assertSoftDeleted('orders', ['id' => 3], 'tenant');
        $this->assertNotSoftDeleted('orders', ['id' => 7], 'tenant');
    }

    // ---------------------------------------------------------------
    // Shipping and tracking
    // ---------------------------------------------------------------

    public function test_shipments_export_as_csv_or_xml(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $shipments = app(ShipmentController::class);
        $created = $shipments->store($this->request('POST', '/x', ['orderId' => '1001', 'trackingId' => 'TRK<1> & "2"', 'dateShipped' => '2026-12-01']));
        $this->assertSame(201, $created->status(), $created->getContent());

        $download = function (string $uri) use ($shipments) {
            $response = $shipments->exportCSV($this->request('GET', $uri));
            // The export flushes while it streams: catch every chunk.
            $body = '';
            ob_start(function (string $chunk) use (&$body) {
                $body .= $chunk;

                return '';
            });
            $response->sendContent();
            ob_end_clean();

            return [$response, $body];
        };

        // CSV stays the default.
        [$response, $csv] = $download('/x');
        $this->assertStringContainsString('shipments.csv', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('"SHIPMENT ID","DATE SHIPPED"', $csv);

        [$response, $body] = $download('/x?format=xml');
        $this->assertStringContainsString('shipments.xml', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('application/xml', $response->headers->get('Content-Type'));
        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, $body);
        $this->assertCount(1, $xml->shipment);
        $this->assertSame('1001', (string) $xml->shipment->orderId);
        $this->assertSame('TRK<1> & "2"', (string) $xml->shipment->trackingNo);
        $this->assertTrue(isset($xml->shipment->billingZipPostcode));

        $this->assertSame(422, $shipments->exportCSV($this->request('GET', '/x?format=pdf'))->getStatusCode());
    }

    public function test_shipments_and_tracking_resolve_by_order_number(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $shipments = app(ShipmentController::class);

        $created = $shipments->store($this->request('POST', '/x', ['orderId' => '1001', 'trackingId' => 'TRK1', 'dateShipped' => '2026-12-01']));
        $this->assertSame(201, $created->status(), $created->getContent());
        $this->assertSame('1001', $created->getData(true)['data']['orderId']);
        $this->assertSame(50, (int) DB::table('shipments')->value('order_id'));

        $byOrder = $shipments->getShipmentByOrderId($this->request('GET', '/x?order_id=1001'));
        $this->assertSame(200, $byOrder->status());
        $this->assertSame(404, $shipments->getShipmentByOrderId($this->request('GET', '/x?order_id=50'))->status());

        $search = $shipments->index($this->request('GET', '/x?keyword=1001'))->getData(true)['data'];
        $this->assertCount(1, $search);
        $this->assertCount(0, $shipments->index($this->request('GET', '/x?keyword=50'))->getData(true)['data'], 'orders.id is not searchable.');
        $this->assertCount(1, $shipments->index($this->request('GET', '/x?orderIdFrom=1000&orderIdTo=1001'))->getData(true)['data']);
        $this->assertCount(0, $shipments->index($this->request('GET', '/x?orderIdFrom=40&orderIdTo=60'))->getData(true)['data']);

        try {
            $shipments->store($this->request('POST', '/x', ['orderId' => '2002', 'dateShipped' => '2026-12-01']));
            $this->fail('Another store\'s order must not get a shipment.');
        } catch (ModelNotFoundException) {
        }

        $tracking = app(OrderTrackingImportController::class)
            ->setSingle($this->request('POST', '/x', ['trackingNumber' => '1Z999']), '3');
        $this->assertSame(200, $tracking->status(), $tracking->getContent());
        $this->assertSame('1Z999', DB::table('orders')->where('id', 7)->value('tracking_number'));
        $this->assertNull(DB::table('orders')->where('id', 3)->value('tracking_number'), 'Tracking is for placed orders only.');

        try {
            app(OrderTrackingImportController::class)->setSingle($this->request('POST', '/x', ['trackingNumber' => 'X']), '2002');
            $this->fail('Another store\'s order must not be updated.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertNull(DB::table('orders')->where('id', 60)->value('tracking_number'));
    }

    public function test_tracking_import_matches_order_numbers_in_the_current_store_only(): void
    {
        $this->request('POST', '/x');
        $import = new \App\Imports\OrderTrackingImport(storeId: self::STORE_ID, hasHeaders: true);
        $import->collection(collect([
            collect(['orderId' => '1001', 'orderNumber' => null, 'trackingNumber' => 'T-1001', 'storeId' => null]),
            // orders.id 7 is not an order number; another store's number; a
            // forged Store Id column must not reach store 5.
            collect(['orderId' => '7', 'orderNumber' => null, 'trackingNumber' => 'T-7']),
            collect(['orderId' => null, 'orderNumber' => '2002', 'trackingNumber' => 'T-2002', 'storeId' => self::OTHER_STORE_ID]),
        ]));

        $this->assertSame('T-1001', DB::table('orders')->where('id', 50)->value('tracking_number'));
        $this->assertNull(DB::table('orders')->where('id', 7)->value('tracking_number'));
        $this->assertNull(DB::table('orders')->where('id', 60)->value('tracking_number'));
        $this->assertSame(1, $import->summary['updated']);
    }

    // ---------------------------------------------------------------
    // Invoices, export, packing slip
    // ---------------------------------------------------------------

    public function test_invoices_export_and_packing_slips_select_orders_by_number(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $controller = app(OrderController::class);
        $this->request('GET', '/x');

        $invoice = $controller->downloadInvoice('1001');
        $this->assertSame(200, $invoice->getStatusCode());
        $this->assertStringContainsString('invoice-1001.pdf', (string) $invoice->headers->get('content-disposition'));

        try {
            $controller->downloadInvoice('50');
            $this->fail('An internal id is not an invoice id.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        try {
            $controller->downloadInvoice('2002');
            $this->fail('Another store\'s invoice.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $export = $controller->exportToExcel($this->request('GET', '/x', ['order_ids' => ['1001']]));
        $this->assertSame(200, $export->getStatusCode());
        $rows = array_map('str_getcsv', file($export->getFile()->getPathname(), FILE_IGNORE_NEW_LINES));
        $this->assertSame('Order ID', $rows[0][0]);
        $this->assertCount(2, $rows);
        $this->assertSame('1001', $rows[1][0]);

        $slip = app(ShipmentController::class)->printPackingSlip('1001');
        $this->assertSame(200, $slip->getStatusCode());
        $this->assertStringContainsString('packing-slip-1001.pdf', (string) $slip->headers->get('content-disposition'));
        $this->assertSame(404, app(ShipmentController::class)->printPackingSlip('50')->getStatusCode());
    }

    // ---------------------------------------------------------------
    // Payments: capture, refund
    // ---------------------------------------------------------------

    public function test_capture_reports_the_order_number_and_refund_resolves_by_it(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        DB::table('payments')->insert([
            'order_id' => 50, 'stripe_session_id' => 'pi_cap', 'amount' => 25, 'payment_status' => 'authorized',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $intent = fn (string $status) => [
            'id' => 'pi_cap', 'object' => 'payment_intent', 'status' => $status, 'amount' => 2500,
            'amount_received' => $status === 'succeeded' ? 2500 : 0, 'currency' => 'usd', 'livemode' => false,
        ];
        $this->stripeApi
            ->on('GET', '/v1/payment_intents/pi_cap', $intent('requires_capture'))
            ->on('POST', '/v1/payment_intents/pi_cap/capture', $intent('succeeded'));

        $capture = app(StripePaymentController::class)
            ->capturePayment($this->request('POST', '/x', ['payment_intent_id' => 'pi_cap']));
        $this->assertSame(200, $capture->status(), $capture->getContent());
        $this->assertSame('1001', $capture->getData(true)['order_id']);
        $this->assertSame('completed', DB::table('payments')->value('payment_status'));
        $this->assertSame('Awaiting Fulfillment', DB::table('orders')->where('id', 50)->value('status'));

        // Refund by internal id is refused; by order number it refunds the
        // payment linked through payments.order_id = orders.id.
        $this->stripeApi->requests = [];
        $this->stripeApi->on('POST', '/v1/refunds', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded']);
        $this->assertSame(500, app(OrderController::class)->refund('50')->status());
        $this->assertSame([], $this->stripeApi->requests);

        $refund = app(OrderController::class)->refund('1001');
        $this->assertSame(200, $refund->status(), $refund->getContent());
        $this->assertSame('refunded', DB::table('payments')->value('payment_status'));
        $this->assertSame('Refunded', DB::table('orders')->where('id', 50)->value('status'));
        $this->assertContains('Idempotency-Key: order_refund_50', $this->stripeApi->requests[0]['headers'], 'Idempotency stays on the internal id.');
    }

    // ---------------------------------------------------------------
    // Messages, returns, analytics, logs
    // ---------------------------------------------------------------

    public function test_messages_returns_and_analytics_use_the_order_number(): void
    {
        $this->actingAs($this->shopper, 'sanctum');

        $sent = app(CustomerMessageController::class)
            ->store($this->request('POST', '/x', ['order_id' => '1001', 'subject' => 'Hi', 'message' => 'Where is it?']));
        $this->assertSame(201, $sent->getStatusCode(), $sent->getContent());
        $this->assertSame(50, (int) DB::table('customer_messages')->value('order_id'));
        $this->assertSame('1001', $sent->getData(true)['data']['orderId']);
        $this->assertSame(404, app(CustomerMessageController::class)
            ->store($this->request('POST', '/x', ['order_id' => '2002', 'subject' => 'Hi', 'message' => 'x']))->getStatusCode());

        $return = app(OrderController::class)->submitReturnRequest($this->request('POST', '/x', ['orderId' => '1001', 'reason' => 'Broken']));
        $this->assertSame(200, $return->status(), $return->getContent());
        $this->assertSame(50, (int) DB::table('return_requests')->value('order_id'));
        $this->assertSame('1001', $return->getData(true)['data']['orderId']);
        $this->assertSame(422, app(OrderController::class)->submitReturnRequest($this->request('POST', '/x', ['orderId' => '1001']))->status());
        $this->assertSame(404, app(OrderController::class)->submitReturnRequest($this->request('POST', '/x', ['orderId' => '50']))->status());

        $this->actingAs($this->admin, 'sanctum');
        $messages = app(CustomerMessageController::class)->adminMessages($this->request('GET', '/x?order_id=1001'))->getData(true);
        $this->assertSame('1001', $messages['orderNumber'] ?? null);
        $this->assertCount(1, $messages['data']);
        $this->assertCount(0, app(CustomerMessageController::class)->adminMessages($this->request('GET', '/x?order_id=50'))->getData(true)['data']);

        $details = app(RealtimeController::class)->showSearchOrderDetails('1001');
        $this->assertSame(200, $details->status(), $details->getContent());
        $this->assertSame('1001', $details->getData(true)['data']['info']['id']);
        $this->assertSame(404, app(RealtimeController::class)->showSearchOrderDetails('50')->status());
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function order(int $id, int $storeId, ?string $number, bool $draft = false, ?int $userId = null): void
    {
        $billingId = DB::table('billing_information')->insertGetId([
            'store_id' => $storeId, 'customer_id' => $this->customerId, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@example.test', 'address_line_1' => '1 Test Street', 'payment_method' => 'card',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->insert([
            'id' => $id, 'store_id' => $storeId, 'order_number' => $number, 'is_draft' => $draft,
            'status' => $draft ? 'Draft' : 'Awaiting Payment', 'customer_id' => $this->customerId,
            'user_id' => $userId, 'billing_information_id' => $billingId, 'total_amount' => 25,
            'shipping_cost' => 0, 'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('order_items')->insert([
            'store_id' => $storeId, 'order_id' => $id, 'product_id' => $this->productId,
            'quantity' => 1, 'price' => 25, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function request(string $method, string $uri, array $parameters = []): Request
    {
        $request = Request::create($uri, $method, $parameters);
        $request->attributes->set('resolved_store', DB::connection('central')->table('stores')->where('id', 1)->first());
        if ($user = auth('sanctum')->user()) {
            $request->setUserResolver(fn () => $user);
        }
        $this->app->instance('request', $request);

        return $request;
    }
}
