<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Web\OrderController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Dashboard > Orders list (OrderController::index): keyword search, every
 * filter and sort, on sqlite in-memory (CONCAT added as MySQL has it).
 *
 * Orders of store 10 (number: customer / billing, status, total, created):
 *  1001  Ali Khan          Pending    150.50  today 10:00   Blue Shirt SH-1, Stripe, FedEx Ground, fedex, SAVE10, store
 *  1002  guest Sara Ahmed  Completed   80.00  yesterday     Red Hat HT-9, Cash on Delivery, Flat Rate, preorder, shipped today
 *   999  Bilal Zafar       Shipped   1200.00  9 days ago    payment risk "highest", PayPal
 *  1003  Ali Khan          Cancelled   20.00  40 days ago   PayPal
 * Never listed: draft #2000, other store's #1004, deleted #1005 (unless asked).
 */
class OrderListSearchTest extends TestCase
{
    private const STORE_ID = 10;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 15:00:00', 'UTC'));

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('central');
        DB::purge('tenant');

        DB::connection('tenant')->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        DB::connection('tenant')->getPdo()->sqliteCreateFunction('JSON_UNQUOTE', fn ($value) => $value);

        $s = Schema::connection('tenant');
        $s->create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('order_number')->nullable();
            $t->boolean('is_draft')->default(false);
            $t->string('status')->nullable();
            $t->decimal('total_amount', 12, 2)->default(0);
            $t->unsignedBigInteger('billing_information_id')->nullable();
            $t->string('tracking_carrier_name')->nullable();
            $t->string('fulfillment_source')->nullable();
            $t->string('coupon_code')->nullable();
            $t->string('channel')->nullable();
            $t->string('user_type')->nullable();
            $t->text('billing_address')->nullable();
            $t->timestamp('shipped_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            foreach (['first_name', 'last_name', 'email', 'phone'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('billing_information', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            foreach (['first_name', 'last_name', 'email', 'phone', 'payment_method', 'shipping_method'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        $s->create('order_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->integer('quantity')->default(1);
            $t->decimal('price', 12, 2)->default(0);
            $t->timestamps();
        });
        $s->create('products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->unsignedBigInteger('brand_id')->nullable();
            $t->string('name')->nullable();
            $t->string('sku')->nullable();
            $t->decimal('price', 12, 2)->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('risk_level')->nullable();
            $t->integer('risk_score')->nullable();
            $t->timestamps();
        });
        $s->create('shipments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            foreach (['tracking_number', 'tracking_carrie', 'date_shipped', 'shipping_method', 'shipped_by', 'packing_slip_note'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        $s->create('order_notes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->text('note')->nullable();
            $t->timestamps();
        });
        $s->create('manual_discounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->decimal('discount_amount', 12, 2)->default(0);
            $t->timestamps();
        });
        $s->create('customer_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->string('sender_type')->nullable();
            $t->boolean('is_read')->default(false);
            $t->timestamps();
        });
        $s->create('order_cart_item_products', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->integer('qty')->default(1);
            $t->decimal('price', 12, 2)->default(0);
            $t->timestamps();
        });
        foreach (['product_images' => 'product_id', 'product_contents' => 'product_id', 'product_seo' => 'product_id', 'product_identifiers' => 'product_id'] as $table => $fk) {
            $s->create($table, function (Blueprint $t) use ($fk) {
                $t->id();
                $t->unsignedBigInteger($fk)->nullable();
                $t->timestamps();
            });
        }
        $s->create('order_calculations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->text('coupon')->nullable();
            $t->timestamps();
        });
        $s->create('coupon_code', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('couponCode')->nullable();
            $t->string('discountType')->nullable();
            $t->timestamps();
        });
        $s->create('brands', fn (Blueprint $t) => $t->id());
        $s->create('categories', fn (Blueprint $t) => $t->id());
        $s->create('category_product', function (Blueprint $t) {
            $t->unsignedBigInteger('category_id');
            $t->unsignedBigInteger('product_id');
        });

        $db = DB::connection('tenant');
        $now = Carbon::now();

        $db->table('customers')->insert([
            ['id' => 1, 'store_id' => self::STORE_ID, 'first_name' => 'Ali', 'last_name' => 'Khan', 'email' => 'ali@example.com', 'phone' => '0300111'],
            ['id' => 2, 'store_id' => self::STORE_ID, 'first_name' => 'Bilal', 'last_name' => 'Zafar', 'email' => 'bilal@example.com', 'phone' => '0322333'],
        ]);
        $db->table('billing_information')->insert([
            ['id' => 1, 'customer_id' => 1, 'first_name' => 'Ali', 'last_name' => 'Khan', 'email' => 'ali@example.com', 'phone' => '0300111', 'payment_method' => 'Stripe', 'shipping_method' => 'FedEx Ground'],
            ['id' => 2, 'customer_id' => null, 'first_name' => 'Sara', 'last_name' => 'Ahmed', 'email' => 'sara@test.com', 'phone' => '0311222', 'payment_method' => 'Cash on Delivery', 'shipping_method' => 'Flat Rate'],
            ['id' => 3, 'customer_id' => 2, 'first_name' => 'Bilal', 'last_name' => 'Zafar', 'email' => 'bilal@example.com', 'phone' => '0322333', 'payment_method' => 'PayPal', 'shipping_method' => 'Flat Rate'],
            ['id' => 4, 'customer_id' => 1, 'first_name' => 'Ali', 'last_name' => 'Khan', 'email' => 'ali@example.com', 'phone' => '0300111', 'payment_method' => 'PayPal', 'shipping_method' => 'Flat Rate'],
        ]);

        $order = fn (array $a) => $db->table('orders')->insert($a + [
            'store_id' => self::STORE_ID, 'is_draft' => 0, 'customer_id' => null, 'billing_information_id' => null,
            'tracking_carrier_name' => null, 'fulfillment_source' => null, 'coupon_code' => null, 'channel' => null,
            'shipped_at' => null, 'deleted_at' => null, 'updated_at' => $now,
        ]);
        $order(['id' => 1, 'order_number' => '1001', 'customer_id' => 1, 'billing_information_id' => 1, 'status' => 'Pending', 'total_amount' => 150.50,
            'created_at' => $now->copy()->setTime(10, 0), 'tracking_carrier_name' => 'fedex', 'fulfillment_source' => 'store', 'coupon_code' => 'SAVE10']);
        $order(['id' => 2, 'order_number' => '1002', 'billing_information_id' => 2, 'status' => 'Completed', 'total_amount' => 80,
            'created_at' => $now->copy()->subDay()->setTime(9, 0), 'channel' => 'preorder', 'shipped_at' => $now->copy()->setTime(9, 0)]);
        $order(['id' => 3, 'order_number' => '999', 'customer_id' => 2, 'billing_information_id' => 3, 'status' => 'Shipped', 'total_amount' => 1200,
            'created_at' => $now->copy()->subDays(9)]);
        $order(['id' => 4, 'order_number' => '1003', 'customer_id' => 1, 'billing_information_id' => 4, 'status' => 'Cancelled', 'total_amount' => 20,
            'created_at' => $now->copy()->subDays(40)]);
        $order(['id' => 5, 'order_number' => '2000', 'customer_id' => 1, 'is_draft' => 1, 'status' => 'Draft', 'total_amount' => 5, 'created_at' => $now]);
        $order(['id' => 6, 'order_number' => '1004', 'store_id' => 99, 'customer_id' => 1, 'status' => 'Pending', 'total_amount' => 150.50, 'created_at' => $now]);
        $order(['id' => 7, 'order_number' => '1005', 'customer_id' => 1, 'status' => 'Pending', 'total_amount' => 60, 'created_at' => $now, 'deleted_at' => $now]);

        $db->table('products')->insert([
            ['id' => 1, 'store_id' => self::STORE_ID, 'name' => 'Blue Shirt', 'sku' => 'SH-1', 'price' => 150.50],
            ['id' => 2, 'store_id' => self::STORE_ID, 'name' => 'Red Hat', 'sku' => 'HT-9', 'price' => 80],
        ]);
        $db->table('order_items')->insert([
            ['order_id' => 1, 'product_id' => 1, 'quantity' => 1, 'price' => 150.50],
            ['order_id' => 2, 'product_id' => 2, 'quantity' => 1, 'price' => 80],
        ]);
        $db->table('payments')->insert(['order_id' => 3, 'risk_level' => 'highest', 'risk_score' => 90]);

        request()->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE_ID]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function list(array $query = []): array
    {
        $response = app(OrderController::class)->index(Request::create('/api/dashboard/orders', 'GET', $query));
        $data = $response->getData(true);
        $this->assertSame(200, $response->getStatusCode(), json_encode($data));

        return $data;
    }

    /** Order numbers in the listed order. */
    private function numbers(array $query = []): array
    {
        return array_map('intval', array_column($this->list($query)['data'], 'id'));
    }

    public function test_without_filters_lists_placed_orders_of_the_store_newest_number_first(): void
    {
        // 999 after 1001: numbers compare as numbers, not text.
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers());
    }

    public function test_keyword_order_number(): void
    {
        $this->assertSame([1001], $this->numbers(['keyword' => '1001']));
        $this->assertSame([1003, 1002, 1001], $this->numbers(['keyword' => '100']));
        $this->assertSame([], $this->numbers(['keyword' => '2000'])); // draft
        $this->assertSame([], $this->numbers(['keyword' => '1004'])); // other store
    }

    public function test_keyword_customer_name_email_and_phone(): void
    {
        $this->assertSame([1003, 1001], $this->numbers(['keyword' => 'Ali Khan']));
        $this->assertSame([1003, 1001], $this->numbers(['keyword' => 'khan']));
        $this->assertSame([999], $this->numbers(['keyword' => 'bilal@example']));
        $this->assertSame([999], $this->numbers(['keyword' => '0322']));
    }

    public function test_keyword_guest_billing_name_email_and_phone(): void
    {
        $this->assertSame([1002], $this->numbers(['keyword' => 'Sara Ahmed']));
        $this->assertSame([1002], $this->numbers(['keyword' => 'sara@test.com']));
        $this->assertSame([1002], $this->numbers(['keyword' => '0311222']));
    }

    public function test_keyword_payment_and_shipping_method(): void
    {
        $this->assertSame([1001], $this->numbers(['keyword' => 'Stripe']));
        $this->assertSame([1002], $this->numbers(['keyword' => 'Cash on']));
        $this->assertSame([1001], $this->numbers(['keyword' => 'FedEx Ground']));
    }

    public function test_keyword_product_name_and_sku(): void
    {
        $this->assertSame([1001], $this->numbers(['keyword' => 'shirt']));
        $this->assertSame([1002], $this->numbers(['keyword' => 'HT-9']));
    }

    public function test_keyword_status_and_total(): void
    {
        $this->assertSame([1002], $this->numbers(['keyword' => 'Completed']));
        $this->assertSame([999], $this->numbers(['keyword' => '1200']));
    }

    public function test_status_filters(): void
    {
        $this->assertSame([1001], $this->numbers(['status' => 'Pending']));
        $this->assertSame([1001], $this->numbers(['status' => 'Incomplete']));
        $this->assertSame([999], $this->numbers(['status' => 'High Risk']));
        $this->assertSame([1003], $this->numbers(['status' => 'Cancelled']));
    }

    public function test_customer_and_product_filters(): void
    {
        $this->assertSame([1003, 1001], $this->numbers(['customerId' => 1]));
        $this->assertSame([1002], $this->numbers(['productId' => 2]));
    }

    public function test_payment_shipping_fulfillment_and_coupon_filters(): void
    {
        $this->assertSame([1001], $this->numbers(['paymentMethod' => 'Stripe']));
        $this->assertSame([1003, 999], $this->numbers(['paymentMethod' => 'PayPal']));
        $this->assertSame([1001], $this->numbers(['shippingProvider' => 'fedex']));
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers(['shippingProvider' => 'any']));
        $this->assertSame([1003, 1002, 999], $this->numbers(['shippingMethod' => 'Flat Rate']));
        $this->assertSame([1001], $this->numbers(['fulfillmentSource' => 'store']));
        $this->assertSame([1001], $this->numbers(['coupon' => 'SAVE10']));
    }

    public function test_guest_and_preorder_filters(): void
    {
        $this->assertSame([1002], $this->numbers(['guest' => 'true']));
        $this->assertSame([1002], $this->numbers(['preorderYes' => 'true']));
        $this->assertSame([1003, 1001, 999], $this->numbers(['preorderNo' => 'true']));
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers(['preorderYes' => 'true', 'preorderNo' => 'true']));
    }

    public function test_order_number_and_total_ranges(): void
    {
        $this->assertSame([1002, 1001], $this->numbers(['orderIdFrom' => 1000, 'orderIdTo' => 1002]));
        $this->assertSame([999], $this->numbers(['orderIdTo' => 999]));
        $this->assertSame([1001, 999], $this->numbers(['orderTotalFrom' => 100]));
        $this->assertSame([1003], $this->numbers(['orderTotalTo' => 50]));
        $this->assertSame([1002], $this->numbers(['orderTotalFrom' => 50, 'orderTotalTo' => 100]));
    }

    public function test_date_ranges_on_the_order_date(): void
    {
        $this->assertSame([1001], $this->numbers(['dateRange' => 'today']));
        $this->assertSame([1002], $this->numbers(['dateRange' => 'yesterday']));
        $this->assertSame([1002, 1001], $this->numbers(['dateRange' => 'last-7-days']));
        $this->assertSame([1002, 1001, 999], $this->numbers(['dateRange' => 'Last 30 days']));
        $this->assertSame([1002, 1001, 999], $this->numbers(['dateRange' => 'this_month']));
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers(['dateRange' => 'thisYear']));
        $this->assertSame([1002, 999], $this->numbers(['dateRange' => 'custom', 'dateFrom' => '2026-12-01', 'dateTo' => '2026-12-10']));
    }

    public function test_date_ranges_on_the_shipped_date(): void
    {
        $this->assertSame([1002], $this->numbers(['dateRange' => 'today', 'dateType' => 'shipped-date']));
        $this->assertSame([1002, 1001], $this->numbers(['dateRange' => 'today', 'dateType' => 'both']));
    }

    public function test_deleted_orders(): void
    {
        $this->assertSame([1005], $this->numbers(['deletedOrder' => 'only']));
        $this->assertSame([1005, 1003, 1002, 1001, 999], $this->numbers(['deletedOrder' => 'with']));
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers(['deletedOrder' => 'ignore']));
    }

    public function test_filters_combine(): void
    {
        $this->assertSame([1001], $this->numbers(['keyword' => 'ali', 'status' => 'Pending', 'dateRange' => 'today']));
        $this->assertSame([], $this->numbers(['customerId' => 1, 'guest' => 'true']));
    }

    public function test_sorting(): void
    {
        $this->assertSame([999, 1001, 1002, 1003], $this->numbers(['sortBy' => 'id', 'sortDirection' => 'asc']));
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers(['sortBy' => 'total', 'sortDirection' => 'asc']));
        $this->assertSame([1003, 999, 1002, 1001], $this->numbers(['sortBy' => 'date', 'sortDirection' => 'asc']));
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers(['sortBy' => 'status', 'sortDirection' => 'asc']));
    }

    public function test_sort_by_order_total_in_camel_case(): void
    {
        $this->assertSame([1003, 1002, 1001, 999], $this->numbers(['sortBy' => 'orderTotal', 'sortDirection' => 'asc']));
    }

    public function test_sort_by_customer_uses_the_billing_name_for_guests(): void
    {
        // Ali Khan (1003, 1001), Bilal Zafar (999), guest Sara Ahmed (1002).
        $this->assertSame([1003, 1001, 999, 1002], $this->numbers(['sortBy' => 'customer', 'sortDirection' => 'asc']));
    }

    public function test_sort_by_customer_uses_the_name_on_a_guest_order_that_shares_a_customer_record(): void
    {
        // 1003 is a guest order linked to Ali Khan's record, placed as Zoe Khan.
        $db = DB::connection('tenant');
        $db->table('orders')->where('id', 4)->update(['user_type' => 'guest']);
        $db->table('billing_information')->where('id', 4)->update(['first_name' => 'Zoe']);

        $this->assertSame([1001, 999, 1002, 1003], $this->numbers(['sortBy' => 'customer', 'sortDirection' => 'asc']));

        // Billing name (shown in the list) wins over the shipping name.
        $db->table('orders')->where('id', 4)->update(['billing_address' => json_encode(['firstName' => 'Aaron', 'lastName' => 'Khan'])]);
        $this->assertSame([1003, 1001, 999, 1002], $this->numbers(['sortBy' => 'customer', 'sortDirection' => 'asc']));
    }

    public function test_pagination(): void
    {
        $data = $this->list(['perPage' => 2]);

        $this->assertSame([1003, 1002], array_map('intval', array_column($data['data'], 'id')));
        $this->assertSame(4, $data['pagination']['total']);
        $this->assertSame(2, $data['pagination']['totalPages']);
        // The paginator reads the page from the current request.
        request()->query->set('page', 2);
        $this->assertSame([1001, 999], array_map('intval', array_column($this->list(['perPage' => 2])['data'], 'id')));
    }
}
