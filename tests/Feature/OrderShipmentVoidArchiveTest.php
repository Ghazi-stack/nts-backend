<?php

namespace Tests\Feature;

use App\Events\ShipmentCreated;
use App\Http\Controllers\api\Admin\OrderActionController;
use App\Http\Controllers\api\Web\OrderController;
use App\Http\Controllers\api\Web\ShipmentController;
use App\Models\Order;
use App\Models\Payment;
use App\Services\CouponDiscountCalculator;
use App\Services\OrderFulfillment;
use App\Services\OrderStatusNotificationService;
use App\Services\Refunds\StripeRefundGateway;
use App\Support\ClientIp;
use App\Support\CheckoutBillingAddress;
use App\Support\OrderMoney;
use App\Support\ShippingMethodLabel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * BigCommerce order behaviour: shipping an order in parts, voiding an open
 * card authorization, archiving, stock return on cancel, and the checkout
 * rules around billing address, IP and handling fee.
 */
class OrderShipmentVoidArchiveTest extends TestCase
{
    private const STORE = 4;

    private object $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');
        $this->createSchema();
        Mail::fake();
        Event::fake([ShipmentCreated::class]);

        $this->gateway = new class extends StripeRefundGateway {
            public array $voids = [];
            public ?string $error = null;

            public function void(Payment $payment, string $idempotencyKey): string
            {
                if ($this->error) {
                    throw new \RuntimeException($this->error);
                }
                $this->voids[] = $payment->stripe_session_id;

                return $payment->stripe_session_id;
            }
        };
        $this->app->instance(StripeRefundGateway::class, $this->gateway);
        $this->app->instance(OrderStatusNotificationService::class, \Mockery::mock(OrderStatusNotificationService::class)->shouldIgnoreMissing());
    }

    protected function tearDown(): void
    {
        DB::purge('tenant');
        DB::purge('central');
        parent::tearDown();
    }

    // ------------------------------------------------------------ shipments

    public function test_order_ships_in_parts_until_nothing_is_left(): void
    {
        $this->order();

        $first = $this->ship(['products' => [['productId' => 1, 'quantity' => 1], ['productId' => 2, 'quantity' => 0]], 'updateStatusAndNotify' => true, 'trackingId' => 'T1']);
        $this->assertSame(201, $first->status());
        $data = $first->getData(true);
        $this->assertSame('Partially Shipped', $data['orderStatus']);
        $this->assertFalse($data['isFullyShipped']);
        $this->assertCount(1, $data['data']['orderProducts']);
        $this->assertSame(1, $data['data']['orderProducts'][0]['quantity']);
        $this->assertSame(1, $data['data']['totalItems']);
        $this->assertSame('Partially Shipped', Order::first()->status);

        $progress = app(OrderFulfillment::class)->progress(Order::first());
        $this->assertSame([1 => 2, 2 => 1], $progress['remaining']);
        $this->assertTrue(app(OrderFulfillment::class)->canShip(Order::first()));

        $this->assertInvalid(fn () => $this->ship(['products' => [['productId' => 1, 'quantity' => 3]]]), 'products.0.quantity');
        $this->assertInvalid(fn () => $this->ship(['products' => [['productId' => 1, 'quantity' => 0]]]), 'products');
        $this->assertInvalid(fn () => $this->ship(['products' => [['productId' => 9, 'quantity' => 1]]]), 'products.0.productId');

        // No products: everything left.
        $second = $this->ship(['updateStatusAndNotify' => true])->getData(true);
        $this->assertSame('Shipped', $second['orderStatus']);
        $this->assertTrue($second['isFullyShipped']);
        $this->assertSame(3, $second['data']['totalItems']);
        $this->assertSame('T1', Order::first()->tracking_number, 'a shipment without tracking keeps the number');

        $this->assertSame(409, $this->ship([])->status());
        $this->assertFalse(app(OrderFulfillment::class)->canShip(Order::first()));

        $events = DB::connection('tenant')->table('order_timelines')->orderBy('id')->pluck('title')->all();
        $this->assertSame(['Shipment created', 'Order status changed', 'Shipment created', 'Order status changed'], $events);
        $details = (string) DB::connection('tenant')->table('order_timelines')->value('details');
        $this->assertStringNotContainsString('packing_slip_note', $details);
        $this->assertStringContainsString('1 x Product 1', $details);
    }

    public function test_notify_flag_and_earlier_requests(): void
    {
        $this->order();
        $this->ship(['products' => [['productId' => 1, 'quantity' => 1]], 'updateStatusAndNotify' => false]);
        Event::assertNotDispatched(ShipmentCreated::class);
        $this->assertSame('Awaiting Fulfillment', Order::first()->status);

        // The earlier request (no flag): email, no status change.
        $this->ship([]);
        Event::assertDispatchedTimes(ShipmentCreated::class, 1);
        $this->assertSame('Awaiting Fulfillment', Order::first()->status);
    }

    public function test_shipment_without_items_means_the_whole_order(): void
    {
        $this->order();
        DB::connection('tenant')->table('shipments')->insert(['store_id' => self::STORE, 'order_id' => 1, 'date_shipped' => '2026-12-01']);

        $progress = app(OrderFulfillment::class)->progress(Order::first());
        $this->assertSame(0, $progress['totalRemaining']);
        $this->assertSame(409, $this->ship([])->status());
    }

    public function test_email_dates_name_the_time_zone(): void
    {
        $date = \App\Support\StoreFormat::dateTimeWithZone('2026-12-19 15:43:00', 1);
        $this->assertStringStartsWith(\App\Support\StoreFormat::dateTime('2026-12-19 15:43:00', 1), $date);
        $this->assertMatchesRegularExpression('/ (UTC[+-]\d+|[A-Z]{2,5})$/', $date);
        $this->assertNull(\App\Support\StoreFormat::dateTimeWithZone(null, 1));
    }

    public function test_shipment_rows_carry_tracking(): void
    {
        $this->order();
        $this->ship([]);
        \App\Models\Shipment::query()->update(['tracking_number' => '7712', 'tracking_carrie' => 'FedEx']);

        $rows = \App\Http\Resources\OrderResource::shipmentRows(Order::first());
        $this->assertCount(1, $rows);
        $this->assertSame('7712', $rows[0]['trackingNumber']);
        $this->assertSame('https://www.fedex.com/fedextrack/?trknbr=7712', $rows[0]['trackingUrl']);
    }

    /** The dashboard's "View 50" sends perPage; pageSize keeps working. */
    public function test_shipment_list_accepts_per_page(): void
    {
        $size = fn (array $query) => app(ShipmentController::class)
            ->index($this->request('GET', $query))->getData(true)['pagination']['pageSize'];

        $this->assertSame(20, $size([]));
        $this->assertSame(50, $size(['perPage' => 50]));
        $this->assertSame(100, $size(['perPage' => 5000]));
        $this->assertSame(5, $size(['pageSize' => 5, 'perPage' => 50]));
    }

    public function test_deleting_a_shipment_frees_its_units(): void
    {
        $this->order();
        $id = $this->ship([])->getData(true)['data']['id'];
        $this->assertSame(2, \App\Models\ShipmentItem::count());
        $this->assertNotNull(Order::first()->shipped_at);

        $this->app['validator']->setPresenceVerifier(tap(
            new \Illuminate\Validation\DatabasePresenceVerifier($this->app['db']),
            fn ($verifier) => $verifier->setConnection('tenant')
        ));
        DB::setDefaultConnection('tenant');
        $this->assertSame(200, app(ShipmentController::class)->destroy($this->request('DELETE', ['ids' => [$id]]))->status());
        $this->assertSame(0, \App\Models\ShipmentItem::count());
        $this->assertNull(Order::first()->shipped_at);
        $this->assertSame(4, app(OrderFulfillment::class)->progress(Order::first())['totalRemaining']);
    }

    // ------------------------------------------------------------ void

    public function test_void_releases_the_authorization_and_cancels(): void
    {
        $this->order('authorized');
        $response = app(OrderActionController::class)->void('600201', app(\App\Services\OrderVoidService::class));

        $this->assertSame(200, $response->status());
        $this->assertSame(['pi_test'], $this->gateway->voids);
        $this->assertSame('Cancelled', Order::first()->status);
        $this->assertSame('cancelled', DB::connection('tenant')->table('payments')->value('payment_status'));
        $this->assertSame('Void', $response->getData(true)['data']['paymentStatusLabel']);
        $this->assertTrue(DB::connection('tenant')->table('order_timelines')->where('event_type', 'payment_voided')->exists());

        $this->assertSame(422, app(OrderActionController::class)->void('600201', app(\App\Services\OrderVoidService::class))->status());
        $this->assertCount(1, $this->gateway->voids);
    }

    public function test_only_open_authorizations_can_be_voided(): void
    {
        $this->order('completed');
        $this->assertSame(422, app(OrderActionController::class)->void('600201', app(\App\Services\OrderVoidService::class))->status());

        DB::connection('tenant')->table('payments')->delete(); // bank deposit, cash on delivery
        $this->assertSame(422, app(OrderActionController::class)->void('600201', app(\App\Services\OrderVoidService::class))->status());
        $this->assertSame([], $this->gateway->voids);
        $this->assertSame('Awaiting Fulfillment', Order::first()->status);
        $this->assertSame(404, app(OrderActionController::class)->void('1', app(\App\Services\OrderVoidService::class))->status());
    }

    public function test_stripe_refusal_changes_nothing_and_released_payment_is_synced(): void
    {
        $this->order('authorized');
        $this->gateway->error = 'Network down';
        $this->assertSame(422, app(OrderActionController::class)->void('600201', app(\App\Services\OrderVoidService::class))->status());
        $this->assertSame('Awaiting Fulfillment', Order::first()->status);
        $this->assertSame('authorized', DB::connection('tenant')->table('payments')->value('payment_status'));

        $this->gateway->error = 'The payment is no longer an open authorization (Stripe status: canceled).';
        $this->assertSame(200, app(OrderActionController::class)->void('600201', app(\App\Services\OrderVoidService::class))->status());
        $this->assertSame('Cancelled', Order::first()->status);
    }

    // ------------------------------------------------------------ archive

    public function test_archive_and_unarchive(): void
    {
        $this->order();
        $controller = app(OrderActionController::class);

        $result = $controller->archive($this->request('POST', ['orderNumbers' => ['600201', '5']]))->getData(true);
        $this->assertSame(['600201'], $result['data']['orderNumbers']);
        $this->assertSame(['5'], $result['data']['notFound']);
        $this->assertNull(Order::first());

        $this->assertSame([], $controller->archive($this->request('POST', ['orderNumbers' => ['600201']]))->getData(true)['data']['orderNumbers']);
        $controller->unarchive($this->request('POST', ['orderNumbers' => ['600201']]));
        $this->assertSame('600201', Order::first()->order_number);
        $this->assertSame(
            ['order_archived', 'order_unarchived'],
            DB::connection('tenant')->table('order_timelines')->orderBy('id')->pluck('event_type')->all()
        );

        DB::connection('tenant')->table('orders')->update(['store_id' => 99]);
        $this->assertSame(404, $controller->archive($this->request('POST', ['orderNumbers' => ['600201']]))->status());
    }

    // ------------------------------------------------------------ status

    public function test_cancel_returns_stock_once_and_only_when_enabled(): void
    {
        $this->order();
        $set = function (string $status) {
            $response = app(OrderController::class)->updateOrderStatus($this->request('PATCH', ['status' => $status]), '600201');
            $this->assertSame(200, $response->status(), $response->getContent());
        };
        $stock = fn () => (int) DB::connection('tenant')->table('products')->where('id', 1)->value('current_stock');

        $set('Cancelled');
        $this->assertSame(5, $stock());

        DB::connection('tenant')->table('inventory_settings')->insert(['store_id' => self::STORE, 'auto_adjust_stock_on_refund_cancel' => 1]);
        $set('Cancelled'); // unchanged status: nothing happens
        $this->assertSame(5, $stock());
        $set('Pending');
        $set('Cancelled');
        $this->assertSame(8, $stock());
        $set('Pending');
        $set('Cancelled');
        $this->assertSame(8, $stock(), 'never returned twice');
    }

    // ------------------------------------------------------------ helpers

    public function test_labels_and_totals(): void
    {
        $this->assertSame('By Weight', ShippingMethodLabel::for('flat_rate_weight'));
        $this->assertSame('FedEx Ground', ShippingMethodLabel::for('FEDEX_GROUND'));
        $this->assertSame('FedEx (FedEx Ground)', ShippingMethodLabel::for('FedEx (FedEx Ground)'));
        $this->assertNull(ShippingMethodLabel::for(null));

        $order = new Order(['store_id' => self::STORE, 'total_amount' => 163.12, 'currency_code' => 'USD']);
        $this->assertSame(163.12, OrderMoney::currentTotal($order, '54.75'), 'edited order');
        $this->assertSame(163.12, OrderMoney::currentTotal($order, null), 'staff order');
        $this->assertSame(163.12, OrderMoney::currentTotal($order, '163.1200'));

        $tracking = \App\Support\CarrierTracking::class;
        $this->assertStringContainsString('usps.com', $tracking::url('USPS', null, '94 1'));
        $this->assertStringContainsString('fedex.com', $tracking::url('', 'FedEx (FedEx Ground)', '12'));
        $this->assertNull($tracking::url('Groups', null, '12'));
        $this->assertNull($tracking::url('UPS', null, ''));
    }

    public function test_order_ip_comes_from_the_connection(): void
    {
        $from = fn (string $peer, array $headers, ?string $ip, ?string $country) => ClientIp::forOrder(
            Request::create('/', 'POST', server: ['REMOTE_ADDR' => $peer] + $headers), $ip, $country
        );

        $this->assertSame(['ip' => '103.86.53.108', 'country' => null], $from('103.86.53.108', [], '1.1.1.1', 'AU'), 'spoofed');
        $this->assertSame(['ip' => '103.86.53.108', 'country' => 'PK'], $from('103.86.53.108', [], '103.86.53.108', 'PK'));
        $this->assertSame(['ip' => '103.86.53.108', 'country' => 'PK'], $from('103.86.53.108', [], '2a00::1', 'PK'), 'IPv6 and IPv4 cannot be compared');
        $this->assertSame(['ip' => '103.86.53.108', 'country' => null], $from('103.86.53.108', ['HTTP_X_FORWARDED_FOR' => '8.8.8.8', 'HTTP_CF_CONNECTING_IP' => '8.8.8.8', 'HTTP_CF_IPCOUNTRY' => 'US'], '8.8.8.8', 'US'), 'forged headers');
        $this->assertSame(['ip' => '18.88.38.230', 'country' => null], $from('127.0.0.1', ['HTTP_X_FORWARDED_FOR' => '9.9.9.9, 18.88.38.230'], '72.255.0.18', 'PK'), 'behind a local proxy');
        $this->assertSame(['ip' => '18.88.38.230', 'country' => 'US'], $from('172.67.1.1', ['HTTP_CF_CONNECTING_IP' => '18.88.38.230', 'HTTP_CF_IPCOUNTRY' => 'US'], '72.255.0.18', 'PK'), 'behind Cloudflare');
        $this->assertSame(['ip' => '72.255.0.18', 'country' => 'PK'], $from('127.0.0.1', [], '72.255.0.18', 'PK'), 'local development');
    }

    public function test_checkout_billing_address(): void
    {
        $sent = CheckoutBillingAddress::resolve(['firstName' => 'A', 'lastName' => 'B', 'addressLine1' => '10 Downing Street', 'country' => 'GB', 'junk' => 1], self::STORE, 11, null, null, 'a@example.test');
        $this->assertSame('A B', $sent['name']);
        $this->assertSame('a@example.test', $sent['email']);
        $this->assertArrayNotHasKey('junk', $sent);

        $form = fn (string $line) => json_encode(['billingFirstName' => 'QA', 'billingLastName' => 'London', 'billingAddress1' => $line, 'billingCountry' => 'GB']);
        DB::connection('tenant')->table('checkout_form_data')->insert([
            ['store_id' => self::STORE, 'user_id' => 11, 'session_id' => null, 'quote_token' => null, 'billing_form_data' => $form('Mine'), 'updated_at' => now()],
            ['store_id' => self::STORE, 'user_id' => null, 'session_id' => 'guest-1', 'quote_token' => null, 'billing_form_data' => $form('Guest'), 'updated_at' => now()],
            ['store_id' => self::STORE, 'user_id' => 11, 'session_id' => null, 'quote_token' => 'Q', 'billing_form_data' => $form('Quote'), 'updated_at' => now()],
        ]);
        $line = fn (...$args) => CheckoutBillingAddress::resolve(null, ...$args)['addressLine1'] ?? null;
        $this->assertSame('Mine', $line(self::STORE, 11, 'guest-1', null, null));
        $this->assertSame('Guest', $line(self::STORE, null, 'guest-1', null, null));
        $this->assertSame('Quote', $line(self::STORE, 11, null, 'Q', null));
        $this->assertNull($line(5, 11, null, null, null), 'another store');
        $this->assertNull($line(self::STORE, null, null, null, null));
    }

    public function test_free_shipping_coupon_keeps_the_separate_handling_fee(): void
    {
        $coupon = new \App\Models\CouponCode();
        $coupon->forceFill(['store_id' => self::STORE, 'enabled' => 1, 'discountType' => 'free_shipping', 'couponCode' => 'SHIP']);
        $result = app(CouponDiscountCalculator::class)->calculate($coupon, [['product_id' => 1, 'quantity' => 1, 'price' => 78.77]], [
            'shippingCost' => 18.55, 'handlingFee' => 10.55, 'decimals' => 2,
        ]);
        $this->assertTrue($result['valid'], (string) $result['message']);
        $this->assertSame(8.0, $result['shippingDiscount']);
    }

    // ------------------------------------------------------------ fixtures

    private function assertInvalid(callable $call, string $key): void
    {
        try {
            $call();
            $this->fail('Expected a validation error on ' . $key);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    private function ship(array $body)
    {
        return app(ShipmentController::class)->store($this->request('POST', ['orderId' => '600201', 'dateShipped' => '2026-12-19'] + $body));
    }

    /** A dashboard request of store 4 (resolved as store.hash does). */
    private function request(string $method, array $body): Request
    {
        $request = Request::create('/api/dashboard/x', $method, $body);
        $request->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE, 'name' => 'QA']);
        $this->app->instance('request', $request);

        return $request;
    }

    /** 3 x product 1, 1 x product 2. */
    private function order(string $paymentStatus = 'completed'): void
    {
        $this->request('GET', []);
        $db = DB::connection('tenant');
        $db->table('billing_information')->insert(['id' => 1, 'store_id' => self::STORE, 'first_name' => 'QA', 'last_name' => 'Buyer', 'email' => 'qa@example.test']);
        $db->table('orders')->insert([
            'id' => 1, 'store_id' => self::STORE, 'user_id' => 11, 'status' => 'Awaiting Fulfillment', 'is_draft' => 0, 'order_number' => '600201',
            'billing_information_id' => 1, 'shipping_cost' => 10, 'total_amount' => 50, 'currency_code' => 'USD', 'currency_symbol' => '$', 'exchange_rate' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([1 => 3, 2 => 1] as $productId => $quantity) {
            $db->table('products')->insert(['id' => $productId, 'store_id' => self::STORE, 'name' => 'Product ' . $productId, 'sku' => 'P' . $productId, 'current_stock' => 5]);
            $db->table('order_items')->insert(['store_id' => self::STORE, 'order_id' => 1, 'product_id' => $productId, 'quantity' => $quantity, 'price' => 10]);
        }
        $db->table('payments')->insert(['order_id' => 1, 'stripe_session_id' => 'pi_test', 'payment_status' => $paymentStatus, 'amount' => 50, 'stripe_currency' => 'USD']);
    }

    private function createSchema(): void
    {
        $schema = Schema::connection('tenant');
        $table = function (string $name, array $columns, bool $softDeletes = false) use ($schema) {
            $schema->create($name, function (Blueprint $t) use ($columns, $softDeletes) {
                $t->id();
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
                $t->timestamps();
                if ($softDeletes) {
                    $t->softDeletes();
                }
            });
        };
        $table('orders', ['store_id', 'customer_id', 'user_id', 'status', 'order_number', 'billing_information_id', 'tracking_number',
            'currency_code', 'currency_symbol', 'exchange_rate', 'channel', 'shipped_at', 'shipping_cost', 'total_amount', 'coupon_code'], true);
        $schema->table('orders', fn (Blueprint $t) => $t->boolean('is_draft')->default(false));
        $table('order_items', ['store_id', 'order_id', 'product_id', 'quantity', 'price']);
        $table('products', ['store_id', 'name', 'sku', 'current_stock'], true);
        $table('product_images', ['product_id', 'store_id', 'url', 'path']);
        $table('product_seo', ['product_id', 'product_url', 'page_title', 'meta_description']);
        $table('product_contents', ['product_id', 'description']);
        $table('product_identifiers', ['product_id', 'sku', 'mpn', 'upc', 'gtin', 'bpn']);
        $table('customer_messages', ['order_id', 'store_id']);
        $table('currencies', ['store_id', 'code', 'symbol', 'is_default', 'is_active', 'exchange_rate', 'decimal_places']);
        $table('payments', ['order_id', 'stripe_session_id', 'payment_status', 'amount', 'stripe_account_id', 'stripe_currency']);
        $table('customers', ['store_id', 'first_name', 'last_name', 'email'], true);
        $table('billing_information', ['store_id', 'first_name', 'last_name', 'company_name', 'email', 'phone', 'address_line_1', 'address_line_2', 'city', 'state', 'zip', 'country', 'payment_method', 'shipping_method', 'shipping_data']);
        $table('order_timelines', ['order_id', 'store_id', 'event_type', 'title', 'details', 'icon']);
        $table('inventory_settings', ['store_id', 'auto_adjust_stock_on_refund_cancel']);
        $table('shipments', ['order_id', 'store_id', 'shipped_to', 'date_shipped', 'shipping_method', 'tracking_carrie', 'shipped_by', 'packing_slip_note', 'tracking_number']);
        $table('checkout_form_data', ['store_id', 'user_id', 'session_id', 'quote_token', 'billing_form_data', 'shipping_form_data']);
        (require base_path('database/migrations/tenant/2026_12_19_000001_create_shipment_items_table.php'))->up();
    }
}
